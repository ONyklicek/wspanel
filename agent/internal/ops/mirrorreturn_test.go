package ops

import (
	"context"
	"testing"
	"time"
)

func TestTheMainServerIsReturnedToOnlyAfterAnOutage(t *testing.T) {
	now := time.Now()
	st := &mirrorState{NodeID: "n2", Home: "n1"}
	st.tookOver(false, false, now)
	if st.ReturnDue || len(st.Outages) != 0 {
		t.Errorf("a planned switchover: %+v", st)
	}
	for range returnMaxOutages + 1 {
		st.tookOver(true, true, now)
	}
	if !st.ReturnDue || len(st.Outages) != 0 || st.TookOver != "restart" {
		t.Errorf("a restart is no outage, but it is returned from: %+v", st)
	}
	for i := range returnMaxOutages {
		if b := returnBlocked(st, now); b != "" {
			t.Fatalf("given up after %d outages", i)
		}
		st.tookOver(true, false, now)
	}
	if !st.ReturnDue || returnBlocked(st, now) != returnBlockedOutages {
		t.Errorf("a server that keeps failing: %+v", st)
	}
	if returnBlocked(st, now.Add(returnWindow+time.Minute)) != "" {
		t.Error("old outages still count")
	}
	// The main server itself, and a mirror without one.
	for _, st := range []*mirrorState{{NodeID: "n1", Home: "n1"}, {NodeID: "n2"}} {
		if st.tookOver(true, false, now); st.ReturnDue {
			t.Errorf("%+v", st)
		}
	}
}

func TestTheMainServerRejoinsByItself(t *testing.T) {
	st := &mirrorState{NodeID: "n1", Home: "n1", Role: roleFenced, Fenced: "replaced"}
	them := &helloInfo{NodeID: "n2", Role: rolePrimary, Return: &returnStatus{Home: "n1", Due: true}}
	if !homeRejoins(st, them) {
		t.Error("it waits for a click")
	}
	them.Return.Blocked = returnBlockedOutages
	if homeRejoins(st, them) {
		t.Error("given up on, and still rejoining")
	}
	them.Return.Blocked, st.Home = "", "n2"
	if homeRejoins(st, them) {
		t.Error("not the main server")
	}
	if homeRejoins(&mirrorState{NodeID: "n1", Home: "n1", Fenced: "replaced"}, &helloInfo{Role: rolePrimary}) {
		t.Error("an older agent says nothing of a return")
	}
}

func TestTheChoiceOfTheMainServerReachesTheOtherNode(t *testing.T) {
	env, _ := testEnv(t)
	_ = saveMirror(env, &mirrorState{Role: rolePrimary, NodeID: "n1", Peer: &mirrorPeer{NodeID: "n2"}, Outages: []time.Time{time.Now()}, ReturnFailed: 3})
	other := &mirrorState{NodeID: "n2", Peer: &mirrorPeer{NodeID: "n1"}, HomeAt: time.Now().Add(time.Hour)} // its clock was ahead
	if err := setHome(other, "n1", 120); err != nil {
		t.Fatal(err)
	}
	if err := setHome(other, "n3", 0); err == nil {
		t.Error("a node that is not here")
	}
	if err := setHome(other, "n1", 5); err == nil {
		t.Error("too soon")
	}
	adoptHome(env, currentMirror(env), &helloInfo{Home: other.Home, ReturnAfter: other.ReturnAfter, HomeAt: other.HomeAt})
	st := currentMirror(env)
	if st.Home != "n1" || st.ReturnAfter != 120 || st.ReturnFailed != 0 || len(st.Outages) != 0 {
		t.Errorf("%+v", st)
	}
	adoptHome(env, st, &helloInfo{Home: "n2", HomeAt: other.HomeAt.Add(-time.Minute)})
	if currentMirror(env).Home != "n1" {
		t.Error("an older choice won")
	}
}

func TestTheReturnWaitsUntilTheMainServerHasEverything(t *testing.T) {
	env, _ := testEnv(t)
	reset := func() {
		returning.Lock()
		returning.since, returning.lastOK, returning.running = time.Time{}, time.Time{}, false
		returning.Unlock()
	}
	reset()
	defer reset()
	st := &mirrorState{Role: rolePrimary, NodeID: "n2", Home: "n1", ReturnDue: true, Peer: &mirrorPeer{NodeID: "n1"}}
	them := &helloInfo{NodeID: "n1", Role: roleStandby, Version: Version, Readiness: &switchReadiness{}}
	tick := func() { returnTick(context.Background(), env, st, them, t.Logf) }
	tick()
	if !returnStatusOf(st).At.IsZero() {
		t.Error("counting down to an incomplete copy")
	}
	them.Readiness.Ready = true
	tick()
	at := returnStatusOf(st).At
	if at.IsZero() {
		t.Fatal("not counting down")
	}
	// A moment behind does not start it again, a real break does.
	them.Readiness.Ready = false
	tick()
	if !returnStatusOf(st).At.Equal(at) {
		t.Error("a blip started the wait again")
	}
	returning.lastOK = time.Now().Add(-2 * returnBlip)
	tick()
	if !returnStatusOf(st).At.IsZero() {
		t.Error("still counting down")
	}

	// The other node silent for a while (no tick at all), then in order
	// again: a new wait, not the rest of the old one.
	them.Readiness.Ready = true
	tick()
	returning.since = time.Now().Add(-returnAfter(st) - time.Minute)
	returning.lastOK = time.Now().Add(-2 * returnBlip)
	tick()
	if at := returnStatusOf(st).At; returning.running || time.Until(at) < returnAfter(st)-time.Minute {
		t.Errorf("returning at once after a long silence (at %v)", at)
	}
}
