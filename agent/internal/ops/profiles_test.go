package ops

import (
	"strings"
	"testing"
)

func TestEndpointsTakeIDsOut(t *testing.T) {
	for in, want := range map[string]string{
		"/orders/123":         "GET /orders/{id}",
		"/orders/123/items/9": "GET /orders/{id}/items/{id}",
		"/u/550e8400-e29b-41d4-a716-446655440000/x": "GET /u/{id}/x",
		"/api/v2/report": "GET /api/v2/report",
		"":               "GET /",
	} {
		if got := endpointOf("GET", in); got != want {
			t.Errorf("%q: %q, want %q", in, got, want)
		}
	}
}

func TestProfilesAreSummedPerHourAndEndpoint(t *testing.T) {
	home := "/srv/sites/shop.example.com"
	data := `{"t":1794099601,"m":"GET","u":"/orders/5","d":120,"s":"/srv/sites/shop.example.com/releases/R1/public/index.php;App\\Http\\Kernel::handle;App\\Orders::show 10\n/srv/sites/shop.example.com/releases/R1/public/index.php;App\\Http\\Kernel::handle;PDOStatement::execute 2"}
{"t":1794099700,"m":"GET","u":"/orders/7","d":80,"s":"/srv/sites/shop.example.com/releases/R1/public/index.php;App\\Http\\Kernel::handle;App\\Orders::show 8"}
not json
{"t":1794103300,"m":"POST","u":"/cart","d":30,"s":"/srv/sites/shop.example.com/releases/R1/public/index.php;App\\Cart::add 3"}
`
	hours := aggregateProfiles([]byte(data), home)
	if len(hours) != 2 {
		t.Fatalf("hours: %d", len(hours))
	}
	ep := hours[1794099600]["GET /orders/{id}"]
	if ep == nil || ep.Requests != 2 || ep.Ms != 200 || ep.Samples != 20 {
		t.Fatalf("%+v", ep)
	}
	if ep.Stacks["~/current/public/index.php;App\\Http\\Kernel::handle;App\\Orders::show"] != 18 {
		t.Fatalf("stacks: %v", ep.Stacks)
	}
	for k := range ep.Stacks {
		if strings.Contains(k, "/releases/") {
			t.Fatal("a release path left in")
		}
	}
}
