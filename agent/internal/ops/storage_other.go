//go:build !linux

package ops

import "os"

type mountedDisk struct{ Mount, Type string }

func mountedDisks() []mountedDisk { return nil }

func dropCache(*os.File) {}

func spinning(string) bool { return false }

var mountBlock = func(string) string { return "" }

func xfsBytes(string) int64 { return 0 }
