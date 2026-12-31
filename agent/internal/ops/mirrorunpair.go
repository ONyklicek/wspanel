package ops

import (
	"context"
	"fmt"
	"log"
	"slices"
	"strings"
	"time"
)

// dropReplicationSource takes away what a standby replicated with: the
// replication accounts and PostgreSQL's slot, on the shared servers and the
// dedicated ones. Best effort: the unpairing is done either way.
func dropReplicationSource(ctx context.Context, env *Env) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
	defer cancel()
	slot := fmt.Sprintf(`SELECT pg_drop_replication_slot(slot_name) FROM pg_replication_slots WHERE slot_name = '%s' AND NOT active`, pgSlot)
	left := fmt.Sprintf(`SELECT count(*) FROM pg_replication_slots WHERE slot_name = '%s'`, pgSlot)
	role := fmt.Sprintf(`DROP ROLE IF EXISTS %s`, replUser)
	pg := func(p postgres) error {
		// The sender behind the closed connection needs a moment to notice.
		for i := 0; ; i++ {
			if _, err := p.psql(ctx, env, "postgres", slot); err != nil {
				return err
			}
			n, err := p.psql(ctx, env, "postgres", left)
			if err != nil || i >= 10 || strings.TrimSpace(n) != "1" {
				break
			}
			time.Sleep(500 * time.Millisecond)
		}
		_, err := p.psql(ctx, env, "postgres", role)
		return err
	}
	say := func(what string, err error) {
		if err != nil {
			log.Printf("mirror: unpaired, but the replication of %s was not taken away: %v", what, err)
		}
	}
	if slices.Contains(env.Cfg.DBEngines, "mariadb") {
		_, err := (mariadb{}).sql(ctx, env, fmt.Sprintf("DROP USER IF EXISTS '%s'@'127.0.0.1';", replUser))
		say("MariaDB", err)
	}
	if slices.Contains(env.Cfg.DBEngines, "postgresql") {
		say("PostgreSQL", pg(postgres{}))
	}
	for _, i := range allDBInstances(env) {
		var err error
		switch e := i.engine(env).(type) {
		case mariadb:
			_, err = e.sql(ctx, env, fmt.Sprintf("DROP USER IF EXISTS '%s'@'localhost';", replUser))
		case postgres:
			err = pg(e)
		}
		say(fmt.Sprintf("dedicated server %d", i.ID), err)
	}
}
