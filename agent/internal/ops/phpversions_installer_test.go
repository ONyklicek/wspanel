package ops

import (
	"os"
	"regexp"
	"testing"
)

// The installer pins apt away from every PHP newer than its PHP_NEWEST: a
// version the agent offers above that could never be installed, and one the
// installer allows above the agent's list would have no setup.
func TestInstallerNewestPHPIsTheAgentsNewest(t *testing.T) {
	src, err := os.ReadFile("../../../provision/install.sh")
	if err != nil {
		t.Fatal(err)
	}
	m := regexp.MustCompile(`(?m)^PHP_NEWEST=([0-9.]+)$`).FindSubmatch(src)
	if m == nil {
		t.Fatal("install.sh sets no PHP_NEWEST")
	}
	if newest := InstallablePHP[len(InstallablePHP)-1]; string(m[1]) != newest {
		t.Errorf("install.sh PHP_NEWEST=%s, the agent's newest installable PHP is %s", m[1], newest)
	}
}
