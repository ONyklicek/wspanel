package ops

import "testing"

func TestTracesFindNPlusOneAndSlowServicesWithoutValues(t *testing.T) {
	data := `{"t":1794099601,"m":"GET","u":"/orders/5","d":420,"c":200,"mem":4194304,"sp":[["sql","select * from orders where id = 5",10,3.5],["sql","select * from items where order_id = 1",15,1],["sql","select * from items where order_id = 2",16,1],["sql","select * from items where order_id = 3",17,1],["sql","select * from items where order_id = 4",18,1],["sql","select * from items where order_id = 5",19,1],["http","https://api.stripe.com/v1/charges?x=secret",30,250],["cache","GET",300,0.5],["view","orders.show",310,40]]}
{"t":1794099700,"m":"GET","u":"/orders/7","d":90,"c":200,"mem":2097152,"sp":[["sql","select * from orders where id = 7",5,2]]}
`
	h := aggregateTraces([]byte(data))[1794099600]["GET /orders/{id}"]
	if h == nil || h.Requests != 2 || h.Ms != 510 {
		t.Fatalf("%+v", h)
	}
	if s := h.ByType["sql"]; s.Count != 7 || s.Ms != 10.5 {
		t.Fatalf("sql: %+v", s)
	}
	if n := h.N1["select * from items where order_id = ?"]; n == nil || n.Requests != 1 || n.MaxRepeat != 5 {
		t.Fatalf("n+1: %+v", h.N1)
	}
	if hs := h.Hosts["https://api.stripe.com"]; hs == nil || hs.Ms != 250 {
		t.Fatalf("hosts (no path, no query): %+v", h.Hosts)
	}
	if len(h.Samples) != 2 || h.Samples[0].Ms != 420 || h.Samples[0].Spans[0][1] != "select * from orders where id = ?" {
		t.Fatalf("samples: slowest first, values out: %+v", h.Samples)
	}
}
