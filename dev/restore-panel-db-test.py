#!/usr/bin/env python3
"""provision/files/restore-panel-db against a database that is in use.

    sudo python3 dev/restore-panel-db-test.py      (Linux, sqlite3; as root)

A rollback restores the panel's database while requests from before may still
have it open: what they read stays whole, what is written afterwards stays
written, and a writer is waited for. Another script can be given as the first
argument.
"""
import os, pathlib, pwd, shutil, sqlite3, subprocess, sys, tempfile, threading, time, unittest

SCRIPT = pathlib.Path(__file__).resolve().parent.parent / "provision/files/restore-panel-db"
if len(sys.argv) > 1 and os.path.exists(sys.argv[1]):
    SCRIPT = pathlib.Path(sys.argv.pop(1)).resolve()
OWNER = pwd.getpwnam("nobody")


class Restore(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir)
        self.db, self.snap = f"{self.dir}/database.sqlite", f"{self.dir}/snapshot.sqlite"
        c = self.connect()
        c.execute("pragma journal_mode=wal")
        c.execute("create table users(name text)")
        c.executemany("insert into users values(?)", [(f"old{i}",) for i in range(500)])
        c.execute("vacuum into ?", (self.snap,))
        c.execute("alter table users add column added_by_upgrade text")
        c.execute("insert into users values('new', 'x')")
        c.close()
        for f in (self.dir, self.db):
            os.chown(f, OWNER.pw_uid, OWNER.pw_gid)

    def connect(self):
        return sqlite3.connect(self.db, isolation_level=None, timeout=5, check_same_thread=False)

    def restore(self, wait_ms=10000, user=OWNER.pw_name):
        return subprocess.run(["bash", str(SCRIPT), self.snap, self.db, user], capture_output=True, text=True,
                              env={**os.environ, "WSPANEL_DB_WAIT_MS": str(wait_ms)})

    def restored(self, extra=0):
        c = self.connect()
        self.assertEqual(c.execute("pragma integrity_check").fetchone()[0], "ok")
        self.assertEqual(len(c.execute("pragma table_info(users)").fetchall()), 1, "the snapshot's schema")
        self.assertEqual(c.execute("select count(*) from users").fetchone()[0], 500 + extra)
        c.close()

    def test_not_in_use(self):
        r = self.restore()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.restored()
        self.assertEqual(os.stat(self.db).st_uid, OWNER.pw_uid)

    def test_a_request_still_reading(self):
        old = self.connect()
        old.execute("begin")
        self.assertEqual(old.execute("select count(*) from users").fetchone()[0], 501)
        r = self.restore()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(old.execute("select count(*) from users").fetchone()[0], 501, "it reads what it began with")
        for f in (self.db, self.db + "-wal", self.db + "-shm"):
            self.assertEqual(os.stat(f).st_uid, OWNER.pw_uid, f"{f}: the panel must be able to write it")
        # The old request ends only after the panel wrote again.
        new = self.connect()
        new.execute("insert into users values('after')")
        old.execute("commit")
        old.close()
        self.assertTrue(os.path.exists(self.db + "-wal"), "the log in use was removed")
        late = self.connect()
        self.assertEqual(late.execute("select count(*) from users").fetchone()[0], 501)
        late.execute("insert into users values('after2')")
        late.close()
        new.close()
        self.restored(extra=2)

    def test_an_idle_connection_goes_on_with_the_restored_data(self):
        old = self.connect()
        old.execute("select count(*) from users").fetchone()
        r = self.restore()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(old.execute("select count(*) from users").fetchone()[0], 500)
        old.execute("insert into users values('late')")
        old.close()
        self.restored(extra=1)

    def test_a_write_under_way_is_waited_for(self):
        w = self.connect()
        w.execute("begin immediate")
        w.execute("insert into users values('late', 'x')")
        threading.Timer(2, lambda: w.execute("commit")).start()
        began = time.time()
        r = self.restore()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertGreater(time.time() - began, 1.5)
        w.close()
        self.restored()

    def test_a_writer_that_never_ends_leaves_everything_as_it_was(self):
        w = self.connect()
        w.execute("begin immediate")
        r = self.restore(wait_ms=500)
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("not restored", r.stderr)
        w.execute("rollback")
        self.assertEqual(w.execute("select count(*) from users").fetchone()[0], 501)
        w.close()

    def test_an_unreadable_database_is_replaced(self):
        for damage in (b"not a database at all" * 500, b""):
            with self.subTest(size=len(damage)):
                pathlib.Path(self.db).write_bytes(damage)
                r = self.restore()
                self.assertEqual(r.returncode, 0, r.stderr)
                self.restored()
                self.assertEqual(os.stat(self.db).st_uid, OWNER.pw_uid)
                self.assertEqual(os.stat(self.db).st_mode & 0o777, 0o600)

    def test_a_link_in_its_place_is_refused(self):
        # The panel user owns the directory; root must not write where it points.
        other = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, other)
        target = f"{other}/roots.sqlite"
        shutil.move(self.db, target)
        before = pathlib.Path(target).read_bytes()
        os.symlink(target, self.db)
        r = self.restore()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("not a regular file", r.stderr)
        self.assertEqual(pathlib.Path(target).read_bytes(), before)

    def test_it_writes_as_the_owner_only(self):
        # A database of root's, readable by everyone, in the panel's directory:
        # what a link swapped in after the check would lead to.
        os.chown(self.db, 0, 0)
        os.chmod(self.db, 0o644)
        before = pathlib.Path(self.db).read_bytes()
        self.assertNotEqual(self.restore().returncode, 0)
        self.assertEqual(pathlib.Path(self.db).read_bytes(), before)

    def test_never_as_root(self):
        before = pathlib.Path(self.db).read_bytes()
        self.assertNotEqual(self.restore(user="root").returncode, 0)
        self.assertEqual(pathlib.Path(self.db).read_bytes(), before)

    def test_a_directory_of_roots_is_not_written(self):
        # /srv/panel is the panel user's too: another directory can stand there.
        os.chown(self.dir, 0, 0)
        os.chmod(self.dir, 0o755)
        os.remove(self.db)
        self.assertNotEqual(self.restore().returncode, 0)
        self.assertFalse(os.path.exists(self.db))

    def test_a_request_that_read_before_cannot_write_after(self):
        old = self.connect()
        old.execute("begin")
        old.execute("select count(*) from users").fetchone()
        self.assertEqual(self.restore().returncode, 0)
        with self.assertRaises(sqlite3.OperationalError):
            old.execute("insert into users values('stale', 'x')")
        old.close()
        self.restored()

    def test_a_missing_database_is_created(self):
        os.remove(self.db)
        r = self.restore()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.restored()

    def test_a_damaged_snapshot_changes_nothing(self):
        pathlib.Path(self.snap).write_bytes(b"x" * 9000)
        self.assertNotEqual(self.restore().returncode, 0)
        c = self.connect()
        self.assertEqual(c.execute("select count(*) from users").fetchone()[0], 501)
        c.close()


if __name__ == "__main__":
    unittest.main(verbosity=2)
