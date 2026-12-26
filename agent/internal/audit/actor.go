package audit

import (
	"strings"
	"unicode"
)

const maxActor = 200

// CleanActor makes the panel's word on who asked fit for one log line: no
// control or invisible formatting characters (a phone names itself), and a
// limited length.
func CleanActor(s string) string {
	s = strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || unicode.Is(unicode.Cf, r) {
			return -1
		}
		return r
	}, strings.ToValidUTF8(s, ""))
	if r := []rune(s); len(r) > maxActor {
		s = string(r[:maxActor])
	}
	return strings.TrimSpace(s)
}
