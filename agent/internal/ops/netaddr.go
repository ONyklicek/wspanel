package ops

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// The server's own IPv4 address: from DHCP, or fixed. A server whose address
// comes from DHCP can wake up under another one, and then the router, DNS and
// the other node of a mirror look for it in vain.
//
// A mistake here cuts the server off, so a change is a trial: the files it
// touches are kept, the agent looks whether the address and the gateway work,
// and unless the panel (which has to get through for that) confirms it in
// time, everything goes back. A reboot or a crash in between goes back too.

// How long the panel has to confirm, and what the checks wait for.
var (
	netConfirmTime = 2 * time.Minute
	netUpWait      = 40 * time.Second
	netCheckEvery  = time.Second
)

type netPlan struct {
	Interface string   `json:"interface"`
	Method    string   `json:"method"` // static | dhcp
	Address   string   `json:"address,omitempty"`
	Prefix    int      `json:"prefix,omitempty"`
	Gateway   string   `json:"gateway,omitempty"`
	DNS       []string `json:"dns,omitempty"`
}

// netFile: a file as it was before the change (nil: it did not exist).
type netFile struct {
	Path string `json:"path"`
	Data []byte `json:"data"`
	Mode uint32 `json:"mode"`
}

type netTrial struct {
	Manager string    `json:"manager"`
	Profile string    `json:"profile,omitempty"` // NetworkManager: the connection
	Plan    netPlan   `json:"plan"`
	Files   []netFile `json:"files"`
	Phase   string    `json:"phase"` // applying | waiting
	Until   time.Time `json:"until"`
}

type netResult struct {
	OK      bool      `json:"ok"`
	Message string    `json:"message,omitempty"`
	At      time.Time `json:"at"`
}

var (
	netMu   sync.Mutex // one change at a time, and its file
	netLast *netResult
)

func netTrialFile(env *Env) string { return env.Cfg.StateDir + "/net-trial.json" }

func loadNetTrial(env *Env) *netTrial {
	b, err := os.ReadFile(netTrialFile(env))
	if err != nil {
		return nil
	}
	var t netTrial
	if json.Unmarshal(b, &t) != nil {
		return nil
	}
	return &t
}

func saveNetTrial(env *Env, t *netTrial) error {
	b, err := json.Marshal(t)
	if err != nil {
		return err
	}
	return env.FS.WriteFile(netTrialFile(env), b, 0o600, fsx.Root)
}

// ---------------------------------------------------------------- now

type netNow struct {
	netPlan
	MAC       string `json:"mac"`
	Manager   string `json:"manager"`
	Supported bool   `json:"supported"`
	Reason    string `json:"reason,omitempty"`
	profile   string
	file      string
}

// mainInterface: the one the default route leaves by, with its own address
// (the mirror's floating IP is not the server's own).
func mainInterface(ctx context.Context, env *Env) (netNow, error) {
	var now netNow
	res, err := env.Exec.Run(ctx, "ip", "-j", "-4", "route", "show", "default")
	if err != nil {
		return now, err
	}
	var routes []struct {
		Gateway string `json:"gateway"`
		Dev     string `json:"dev"`
		Metric  int    `json:"metric"`
	}
	_ = json.Unmarshal([]byte(res.Stdout), &routes)
	if len(routes) == 0 {
		return now, protocol.NotFound("the server has no default IPv4 route")
	}
	best := routes[0]
	for _, r := range routes[1:] {
		if r.Metric < best.Metric {
			best = r
		}
	}
	now.Interface, now.Gateway = best.Dev, best.Gateway
	res, err = env.Exec.Run(ctx, "ip", "-j", "-4", "addr", "show", "dev", best.Dev)
	if err != nil {
		return now, err
	}
	var links []struct {
		Info []struct {
			Local     string `json:"local"`
			Prefix    int    `json:"prefixlen"`
			Scope     string `json:"scope"`
			Secondary bool   `json:"secondary"`
		} `json:"addr_info"`
	}
	_ = json.Unmarshal([]byte(res.Stdout), &links)
	vip := ""
	if st := currentMirror(env); st.VIP != nil {
		vip = st.VIP.Address
	}
	for _, l := range links {
		for _, a := range l.Info {
			if a.Local != "" && a.Local != vip && a.Scope == "global" && !a.Secondary && now.Address == "" {
				now.Address, now.Prefix = a.Local, a.Prefix
			}
		}
	}
	if ifi, err := net.InterfaceByName(best.Dev); err == nil {
		now.MAC = ifi.HardwareAddr.String()
	}
	now.DNS = currentResolvers()
	return now, nil
}

// currentResolvers: the DNS servers in use; behind systemd-resolved's local
// address, the ones it asks.
func currentResolvers() []string {
	for _, f := range []string{"/run/systemd/resolve/resolv.conf", "/etc/resolv.conf"} {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		var out []string
		for _, line := range strings.Split(string(b), "\n") {
			if w := strings.Fields(line); len(w) >= 2 && w[0] == "nameserver" {
				if ip := net.ParseIP(w[1]).To4(); ip != nil && !ip.IsLoopback() && !slices.Contains(out, w[1]) && len(out) < 3 {
					out = append(out, w[1])
				}
			}
		}
		if len(out) > 0 {
			return out
		}
	}
	return []string{}
}

func currentNet(ctx context.Context, env *Env) (netNow, error) {
	now, err := mainInterface(ctx, env)
	if err != nil {
		return now, err
	}
	for _, m := range netManagers {
		if m.detect(ctx, env, &now) {
			now.Manager = m.name()
			break
		}
	}
	now.Supported = now.Manager != "" && now.Reason == ""
	if now.Manager == "" {
		now.Reason = "the network of " + now.Interface + " is not set up by ifupdown, NetworkManager or systemd-networkd"
	}
	return now, nil
}

// sysAddress: how the server gets its address, and a change on trial.
func sysAddress(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	out := map[string]any{"trial": nil, "last": netLastResult(), "mirror_address": ownMirrorAddress(env)}
	if t := loadNetTrial(env); t != nil {
		out["trial"] = map[string]any{"phase": t.Phase, "until": t.Until, "plan": t.Plan}
		out["current"] = nil // changing right now
		if t.Phase == "applying" {
			return out, nil
		}
	}
	now, err := currentNet(ctx, env)
	if err != nil {
		var op *protocol.OpError
		if !errors.As(err, &op) {
			return nil, err
		}
		out["current"] = netNow{Reason: err.Error()}
		return out, nil
	}
	out["current"] = now
	return out, nil
}

func netLastResult() *netResult {
	netMu.Lock()
	defer netMu.Unlock()
	return netLast
}

// ownMirrorAddress: the IP the other node of a mirror looks for this one at.
func ownMirrorAddress(env *Env) string {
	st := currentMirror(env)
	if st.Peer == nil || net.ParseIP(st.Address).To4() == nil {
		return ""
	}
	return st.Address
}

// ---------------------------------------------------------------- a change

// checkNetPlan: what a fixed address must meet.
func checkNetPlan(env *Env, now netNow, p *netPlan) error {
	p.Interface = now.Interface
	if p.Method == "dhcp" {
		*p = netPlan{Interface: now.Interface, Method: "dhcp"}
		return nil
	}
	if p.Method != "static" {
		return protocol.Invalid("method: static or dhcp")
	}
	ip := net.ParseIP(strings.TrimSpace(p.Address)).To4()
	if ip == nil || !ip.IsGlobalUnicast() {
		return protocol.Invalid("address: an IPv4 address")
	}
	if p.Prefix < 8 || p.Prefix > 30 {
		return protocol.Invalid("prefix: 8-30")
	}
	gw := net.ParseIP(strings.TrimSpace(p.Gateway)).To4()
	n := net.IPNet{IP: ip.Mask(net.CIDRMask(p.Prefix, 32)), Mask: net.CIDRMask(p.Prefix, 32)}
	if gw == nil || !n.Contains(gw) || gw.Equal(ip) {
		return protocol.Invalid("gateway: another address in the network " + n.String())
	}
	last := make(net.IP, 4)
	binary.BigEndian.PutUint32(last, binary.BigEndian.Uint32(n.IP)|^binary.BigEndian.Uint32(n.Mask))
	for _, a := range []net.IP{ip, gw} {
		if a.Equal(n.IP) || a.Equal(last) {
			return protocol.Invalid("address: " + a.String() + " is the network's or the broadcast address of " + n.String())
		}
	}
	if len(p.DNS) == 0 || len(p.DNS) > 3 {
		return protocol.Invalid("dns: one to three IP addresses")
	}
	dns := []string{}
	for _, d := range p.DNS {
		a := net.ParseIP(strings.TrimSpace(d)).To4()
		if a == nil {
			return protocol.Invalid("dns: " + d + " is not an IPv4 address")
		}
		dns = append(dns, a.String())
	}
	p.Address, p.Gateway, p.DNS = ip.String(), gw.String(), dns

	st := currentMirror(env)
	if st.VIP != nil && st.VIP.Address == p.Address {
		return protocol.Invalid("address: " + p.Address + " is the mirror's floating IP, the server needs one of its own")
	}
	if st.Peer != nil {
		if st.Peer.Address == p.Address {
			return protocol.Invalid("address: " + p.Address + " is the other server's address")
		}
		// The other node, its firewall and its replication know this one by
		// its address.
		if own := ownMirrorAddress(env); p.Address != now.Address && p.Address != own {
			return protocol.Conflict("the other server of the mirror looks for this one at " + orDash(own) + ": fix this address, or the current one")
		}
	}
	return nil
}

// sysSetAddress puts a change on trial. It answers first: the network goes
// away for a moment.
func sysSetAddress(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p netPlan
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	netMu.Lock()
	defer netMu.Unlock()
	if loadNetTrial(env) != nil {
		return nil, protocol.Conflict("a change of the address is already running")
	}
	if a := mirrorRuntime.currentAction(); a != "" {
		return nil, protocol.Conflict("the mirror is changing roles: try again in a moment")
	}
	now, err := currentNet(ctx, env)
	if err != nil {
		return nil, err
	}
	if !now.Supported {
		return nil, protocol.Conflict(now.Reason)
	}
	if err := checkNetPlan(env, now, &p); err != nil {
		return nil, err
	}
	if p.Method == "static" && p.Address != now.Address && !env.Cfg.DryRun {
		mac, err := arpProbe(p.Interface, net.ParseIP(p.Address))
		if err != nil {
			return nil, fmt.Errorf("checking whether %s is free: %w", p.Address, err)
		}
		if mac != "" {
			return nil, protocol.Conflict(fmt.Sprintf("address: %s is in use by another device (MAC %s)", p.Address, mac))
		}
	}
	m := netManagerNamed(now.Manager)
	paths, err := m.files(ctx, env, now)
	if err != nil {
		return nil, err
	}
	t := &netTrial{Manager: now.Manager, Profile: now.profile, Plan: p, Phase: "applying", Until: time.Now().UTC().Add(netUpWait + netConfirmTime)}
	for _, path := range paths {
		f, err := keepNetFile(path)
		if err != nil {
			return nil, err
		}
		t.Files = append(t.Files, f)
	}
	if err := saveNetTrial(env, t); err != nil {
		return nil, err
	}
	netLast = nil
	if !env.Cfg.DryRun {
		// Only the gateway in use may be silent: it works, and does not
		// answer the probe. A new one that is silent may be a typing error.
		gwSilent := p.Method == "static" && p.Gateway == now.Gateway && !gatewayAnswers(p.Interface, p.Gateway)
		go runNetTrial(context.WithoutCancel(ctx), env, m, now, t, gwSilent)
	}
	return map[string]any{"started": true, "until": t.Until}, nil
}

func keepNetFile(path string) (netFile, error) {
	fi, err := os.Stat(path)
	if errors.Is(err, os.ErrNotExist) {
		return netFile{Path: path}, nil
	}
	if err != nil {
		return netFile{}, err
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return netFile{}, err
	}
	if b == nil {
		b = []byte{}
	}
	return netFile{Path: path, Data: b, Mode: uint32(fi.Mode().Perm())}, nil
}

func gatewayAnswers(iface, gw string) bool {
	mac, err := arpProbe(iface, net.ParseIP(gw))
	return err == nil && mac != ""
}

func runNetTrial(ctx context.Context, env *Env, m netManager, now netNow, t *netTrial, gwSilent bool) {
	time.Sleep(500 * time.Millisecond) // the answer gets out first
	err := m.apply(ctx, env, now, t.Plan)
	if err == nil {
		err = netWorks(ctx, env, t.Plan, gwSilent)
	}
	reconcileVIP(ctx, env) // the floating IP went with the interface
	if err != nil {
		revertNet(ctx, env, "the new setting does not work: "+err.Error())
		return
	}
	netMu.Lock()
	if cur := loadNetTrial(env); cur != nil {
		cur.Phase, cur.Until = "waiting", time.Now().UTC().Add(netConfirmTime)
		_ = saveNetTrial(env, cur)
	}
	netMu.Unlock()
	watchNetTrial(ctx, env)
}

// netWorks: the address is there, with a route out through the gateway asked
// for, and that gateway answers (gwSilent: it did not before either).
func netWorks(ctx context.Context, env *Env, p netPlan, gwSilent bool) error {
	end := time.Now().Add(netUpWait)
	for {
		now, err := mainInterface(ctx, env)
		if err == nil {
			err = netProblem(p, now, func() bool { return gwSilent || gatewayAnswers(p.Interface, p.Gateway) })
		}
		if err == nil {
			return nil
		}
		if time.Now().After(end) {
			return err
		}
		time.Sleep(netCheckEvery)
	}
}

// netProblem: what of the plan is not so.
func netProblem(p netPlan, now netNow, gwAnswers func() bool) error {
	switch {
	case now.Interface != p.Interface || now.Address == "":
		return fmt.Errorf("no address on %s", p.Interface)
	case p.Method != "static":
		return nil
	case now.Address != p.Address:
		return fmt.Errorf("%s has the address %s", p.Interface, now.Address)
	case now.Gateway != p.Gateway:
		return fmt.Errorf("the default route leads through %s", orDash(now.Gateway))
	case !gwAnswers():
		return fmt.Errorf("the gateway %s does not answer", p.Gateway)
	}
	return nil
}

// watchNetTrial goes back when nobody confirms in time.
func watchNetTrial(ctx context.Context, env *Env) {
	for {
		t := loadNetTrial(env)
		if t == nil {
			return // confirmed, or gone back
		}
		if time.Now().After(t.Until) {
			revertNet(ctx, env, "nobody confirmed the new address in time")
			return
		}
		time.Sleep(netCheckEvery)
	}
}

func revertNet(ctx context.Context, env *Env, why string) {
	netMu.Lock()
	defer netMu.Unlock()
	t := loadNetTrial(env)
	if t == nil {
		return
	}
	res := &netResult{Message: why, At: time.Now().UTC()}
	m := netManagerNamed(t.Manager)
	if m == nil {
		_ = os.Remove(netTrialFile(env))
		return
	}
	if err := m.restore(ctx, env, *t); err != nil {
		res.Message += "; going back failed too: " + err.Error()
	}
	reconcileVIP(ctx, env)
	_ = os.Remove(netTrialFile(env))
	netLast = res
}

// putNetFiles: the files as they were.
func putNetFiles(env *Env, files []netFile) error {
	var errs []error
	for _, f := range files {
		if f.Data == nil {
			if err := os.Remove(f.Path); err != nil && !errors.Is(err, os.ErrNotExist) {
				errs = append(errs, err)
			}
			continue
		}
		errs = append(errs, env.FS.WriteFile(f.Path, f.Data, os.FileMode(f.Mode), fsx.Root))
	}
	return errors.Join(errs...)
}

// sysConfirmAddress: the panel got through, the change stays.
func sysConfirmAddress(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	netMu.Lock()
	defer netMu.Unlock()
	t := loadNetTrial(env)
	if t == nil || t.Phase != "waiting" {
		return nil, protocol.Conflict("no change of the address waits for a confirmation")
	}
	if err := os.Remove(netTrialFile(env)); err != nil {
		return nil, err
	}
	netLast = &netResult{OK: true, At: time.Now().UTC()}
	return map[string]any{"confirmed": true}, nil
}

// NetTrialOnStart: the agent (or the machine) started in the middle of a
// trial.
func NetTrialOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	t := loadNetTrial(env)
	if t == nil || env.Cfg.DryRun {
		return
	}
	if t.Phase != "waiting" {
		logf("network: a change of the address was interrupted, going back")
		revertNet(ctx, env, "the change was interrupted")
		return
	}
	logf("network: a changed address waits for its confirmation until %s", t.Until.Format(time.RFC3339))
	watchNetTrial(ctx, env)
}

func cidr(p netPlan) string { return p.Address + "/" + strconv.Itoa(p.Prefix) }
