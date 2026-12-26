package audit

import (
	"strings"
	"testing"
)

func TestCleanActor(t *testing.T) {
	if got := CleanActor(" jana@example.com\n\x1b[31m \u202eiPhone "); got != "jana@example.com[31m iPhone" {
		t.Fatalf("got %q", got)
	}
	if got := CleanActor(strings.Repeat("ž", 500)); len([]rune(got)) != maxActor {
		t.Fatalf("length %d", len([]rune(got)))
	}
}
