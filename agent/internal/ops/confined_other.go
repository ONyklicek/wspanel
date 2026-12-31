//go:build !linux

package ops

import "errors"

func RunRsyncConfined(string, []string) error { return errors.New("only on Linux") }
