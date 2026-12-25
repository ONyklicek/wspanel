package ops

import (
	"slices"
	"testing"
)

func TestMirroredSitesSayWhatEachConsistsOf(t *testing.T) {
	sites := []siteState{
		{Domain: "b.example.com", Valkey: &valkeyConfig{Port: 600, Server: kvRedis}, Mounts: []siteMount{{Name: "archiv"}}},
		{Domain: "a.example.com", Disabled: true},
		{Domain: "own.example.com", Node: "node-x"},
	}
	units := []string{"wspanel-web_b_example_com-horizon@.service", "wspanel-web_b_example_com-valkey.service"}
	got := mirroredSitesOf(sites, func(n string) bool { return slices.Contains(units, n) })
	if len(got) != 2 || got[0].Domain != "a.example.com" || !got[0].Disabled || got[0].KV != "" {
		t.Fatalf("sorted, without the site left out: %+v", got)
	}
	b := got[1]
	if b.KV != kvRedis || !slices.Equal(b.Workers, []string{"horizon"}) || !slices.Equal(b.Mounts, []string{"archiv"}) {
		t.Errorf("%+v", b)
	}
}
