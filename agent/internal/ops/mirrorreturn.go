package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"slices"
	"sync"
	"time"

	"wspanel/agent/internal/protocol"
)

// Coming back to the main server. One of the two nodes may be marked as the
// main one (Home). When the other had to take over because it failed, it
// rejoins by itself however long it was away, is filled again, and once the
// copy is complete and both nodes have been fine for a while, a planned
// switchover (nothing is lost) gives it the service back.
//
// Never after a planned switchover (somebody wanted the other server), and
// not for a server that keeps failing: each return is a short outage.

const (
	returnDefaultAfter = 600
	returnMinAfter     = 60
	returnMaxAfter     = 86400
	// returnMaxOutages in returnWindow, returnMaxFailed switchovers in a row:
	// then it is left to the administrator.
	returnMaxOutages = 3
	returnWindow     = 24 * time.Hour
	returnMaxFailed  = 3
	// returnBlip: a copy a moment behind does not start the wait again.
	returnBlip = time.Minute
)

const (
	returnBlockedOutages = "outages"
	returnBlockedFailed  = "failed"
)

// returnStatus: for both panels, the serving node's word.
type returnStatus struct {
	Home string `json:"home"`
	// Due: the other node serves in the main one's place since an outage.
	Due     bool   `json:"due"`
	Blocked string `json:"blocked,omitempty"` // outages | failed
	// At: when the service goes back if nothing changes (zero: the main node
	// is not ready yet).
	At time.Time `json:"at,omitzero"`
}

var returning struct {
	sync.Mutex
	since, lastOK time.Time
	running       bool
}

func returnAfter(st *mirrorState) time.Duration {
	if st.ReturnAfter == 0 {
		return returnDefaultAfter * time.Second
	}
	return time.Duration(st.ReturnAfter) * time.Second
}

func recentOutages(st *mirrorState, now time.Time) []time.Time {
	return slices.DeleteFunc(slices.Clone(st.Outages), func(t time.Time) bool { return now.Sub(t) > returnWindow })
}

func returnBlocked(st *mirrorState, now time.Time) string {
	if st.ReturnFailed >= returnMaxFailed {
		return returnBlockedFailed
	}
	if len(recentOutages(st, now)) >= returnMaxOutages {
		return returnBlockedOutages
	}
	return ""
}

// returnStatusOf: nil without a main node.
func returnStatusOf(st *mirrorState) *returnStatus {
	if st.Home == "" {
		return nil
	}
	r := &returnStatus{Home: st.Home}
	if st.Role != rolePrimary || st.Home == st.NodeID || !st.ReturnDue {
		return r
	}
	r.Due, r.Blocked = true, returnBlocked(st, time.Now())
	returning.Lock()
	defer returning.Unlock()
	if r.Blocked == "" && !returning.since.IsZero() {
		r.At = returning.since.Add(returnAfter(st)).UTC()
	}
	return r
}

// setHome: which node is the main one ("" = none), decided on either node;
// the other takes it over (adoptHome). Setting it also gives a server that
// was given up on another chance.
func setHome(st *mirrorState, home string, after int) error {
	if home != "" && home != st.NodeID && (st.Peer == nil || home != st.Peer.NodeID) {
		return protocol.Invalid("home: the id of one of the two nodes")
	}
	if after != 0 && (after < returnMinAfter || after > returnMaxAfter) {
		return protocol.Invalid(fmt.Sprintf("return_after: %d-%d seconds", returnMinAfter, returnMaxAfter))
	}
	at := time.Now().UTC()
	if !at.After(st.HomeAt) { // the other node's clock runs ahead
		at = st.HomeAt.Add(time.Second)
	}
	st.Home, st.ReturnAfter, st.HomeAt = home, after, at
	st.Outages, st.ReturnFailed = nil, 0
	return nil
}

// adoptHome: the other node's newer decision.
func adoptHome(env *Env, st *mirrorState, them *helloInfo) {
	if !them.HomeAt.After(st.HomeAt) {
		return
	}
	_, _ = updateMirror(env, func(s *mirrorState) error {
		s.Home, s.ReturnAfter, s.HomeAt = them.Home, them.ReturnAfter, them.HomeAt
		s.Outages, s.ReturnFailed = nil, 0
		return nil
	})
}

// tookOver: in the promotion's change of state. outage: the old primary was
// down, nobody planned this. restart: it had said it was shutting down or
// restarting, which is no sign of a server that keeps failing.
func (s *mirrorState) tookOver(outage, restart bool, now time.Time) {
	s.TookOver = "planned"
	if outage {
		s.TookOver = "outage"
		if restart {
			s.TookOver = "restart"
		}
	}
	s.ReturnFailed = 0
	s.ReturnDue = outage && s.Home != "" && s.Home != s.NodeID
	if s.ReturnDue && !restart {
		s.Outages = append(recentOutages(s, now), now)
	}
}

// homeRejoins: this fenced node is the main one, replaced during its outage,
// and the serving node waits for it.
func homeRejoins(st *mirrorState, them *helloInfo) bool {
	return st.Fenced == "replaced" && st.Home != "" && st.Home == st.NodeID &&
		them.Return != nil && them.Return.Home == st.NodeID && them.Return.Due && them.Return.Blocked == ""
}

// returnReady: whether the service could go back this moment.
func returnReady(st *mirrorState, them *helloInfo) bool {
	return them.Role == roleStandby && them.Action == "" && them.NodeID == st.Home && them.Version == Version &&
		them.Readiness != nil && them.Readiness.Ready
}

// returnTick: on the node serving in the main one's place.
func returnTick(ctx context.Context, env *Env, st *mirrorState, them *helloInfo, logf func(string, ...any)) {
	now := time.Now()
	returning.Lock()
	defer returning.Unlock()
	if returning.running {
		return
	}
	if !st.ReturnDue || st.Home == "" || st.Home == st.NodeID || them == nil {
		returning.since = time.Time{}
		return
	}
	if b := returnBlocked(st, now); b != "" {
		returning.since = time.Time{}
		if returnReported != b {
			returnReported = b
			mirrorRuntime.event("danger", "automatický návrat na hlavní server je zastavený (%s): zkontrolujte ho, pak přepněte ručně nebo znovu uložte nastavení zrcadla",
				map[string]string{returnBlockedOutages: "opakované výpadky", returnBlockedFailed: "přepnutí se opakovaně nepovedlo"}[b])
		}
		return
	}
	returnReported = ""
	if !returnReady(st, them) {
		if now.Sub(returning.lastOK) > returnBlip {
			returning.since = time.Time{}
		}
		return
	}
	// No hello for a while: no tick came here to notice, the wait starts over.
	if now.Sub(returning.lastOK) > returnBlip {
		returning.since = time.Time{}
	}
	returning.lastOK = now
	if returning.since.IsZero() {
		returning.since = now
		mirrorRuntime.event("info", "hlavní server %s má úplnou kopii: provoz se na něj vrátí za %s, když oba servery zůstanou v pořádku", them.Name, returnAfter(st))
	}
	// A deploy cut in half is worse than a later return.
	if now.Sub(returning.since) < returnAfter(st) || mirrorRuntime.busy() || anyDeploy() {
		return
	}
	returning.running = true
	go func() {
		defer func() {
			returning.Lock()
			returning.running, returning.since = false, time.Time{}
			returning.Unlock()
		}()
		mirrorRuntime.event("info", "automatický návrat provozu na hlavní server %s", them.Name)
		if _, err := mirrorSwitchover(context.WithoutCancel(ctx), env, json.RawMessage("{}")); err != nil {
			logf("mirror: returning to the main server: %v", err)
			mirrorRuntime.event("warning", "automatický návrat se nepovedl, tento server obsluhuje dál: %v", err)
			_, _ = updateMirror(env, func(s *mirrorState) error { s.ReturnFailed++; return nil })
		}
	}()
}

// returnReported: the block last reported. Under returning's lock.
var returnReported string

func anyDeploy() bool {
	deploying.Lock()
	defer deploying.Unlock()
	for _, on := range deploying.sites {
		if on {
			return true
		}
	}
	return false
}
