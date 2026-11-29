package ops

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
)

// aptSourcesDir: apt's source parts (a test points it elsewhere).
var aptSourcesDir = "/etc/apt/sources.list.d"

// aptWSPanelSource: the WSPanel repository's source, the one apt can do
// without when a PHP, a driver or the update list is fetched: its packages
// are the panel's own, updated by wspanel-update.
const aptWSPanelSource = "wspanel.sources"

// aptUpdate is apt-get update that the WSPanel repository out of reach does
// not stop, as install.sh's apt_update: GitHub Pages down, or the channel of
// a release that is not published yet (a minor's suite appears with it).
// The retry reads every source but that one from a copy of the source parts,
// and keeps the lists apt already has of it (List-Cleanup off): nothing on
// the server changes, and the next update asks the repository again.
func aptUpdate(ctx context.Context, env *Env) error {
	_, err := env.Exec.RunIO(ctx, nil, nil, "apt-get", "update", "-q")
	if err == nil {
		return nil
	}
	if _, serr := os.Stat(filepath.Join(aptSourcesDir, aptWSPanelSource)); serr != nil {
		return err
	}
	parts, terr := os.MkdirTemp("", "wspanel-apt-sources-")
	if terr != nil {
		return err
	}
	defer os.RemoveAll(parts)
	entries, _ := os.ReadDir(aptSourcesDir)
	for _, e := range entries {
		if e.Name() == aptWSPanelSource || e.IsDir() {
			continue
		}
		if lerr := os.Symlink(filepath.Join(aptSourcesDir, e.Name()), filepath.Join(parts, e.Name())); lerr != nil {
			return err
		}
	}
	if _, rerr := env.Exec.RunIO(ctx, nil, nil, "apt-get", "update", "-q",
		"-o", "Dir::Etc::SourceParts="+parts, "-o", "APT::Get::List-Cleanup=0"); rerr != nil {
		return fmt.Errorf("%w (and without the WSPanel repository: %v)", err, rerr)
	}
	return nil
}
