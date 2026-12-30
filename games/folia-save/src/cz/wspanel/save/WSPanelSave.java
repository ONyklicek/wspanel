package cz.wspanel.save;

import java.lang.reflect.Field;
import java.lang.reflect.Method;
import java.util.Collection;
import java.util.HashMap;
import java.util.List;
import java.util.ArrayList;
import java.util.Map;
import java.util.concurrent.atomic.AtomicInteger;
import org.bukkit.Bukkit;
import org.bukkit.World;
import org.bukkit.command.Command;
import org.bukkit.command.CommandSender;
import org.bukkit.command.ConsoleCommandSender;
import org.bukkit.command.RemoteConsoleCommandSender;
import org.bukkit.entity.Player;
import org.bukkit.plugin.java.JavaPlugin;

/**
 * Saves a running Folia server on request, which Folia itself cannot do (it
 * has no save-all): "wspanel-save" starts, "wspanel-save status" tells how it
 * went. Each part of the world is saved by the thread that owns it, a few per
 * tick, so the players do not notice.
 *
 * Folia's internals are reached by reflection: where they differ, the answer
 * is "failed" and the world is left as it is.
 */
public final class WSPanelSave extends JavaPlugin {
    private static final int GROUP_SHIFT = 2; // 4x4 chunks a task
    private static final int GROUPS_PER_TICK = 4;

    private volatile String state = "idle";

    @Override
    public boolean onCommand(CommandSender sender, Command command, String label, String[] args) {
        if (!(sender instanceof ConsoleCommandSender) && !(sender instanceof RemoteConsoleCommandSender)) {
            return true;
        }
        if (args.length == 0 && !state.startsWith("saving")) {
            state = "saving";
            try {
                new Run().start();
            } catch (Throwable t) {
                fail(t);
            }
        }
        sender.sendMessage("wspanel-save: " + state);
        return true;
    }

    private void fail(Throwable t) {
        state = "failed " + t;
        getLogger().warning("the world was not saved: " + t);
    }

    private final class Run {
        private final AtomicInteger left = new AtomicInteger(1);
        private final AtomicInteger chunks = new AtomicInteger();
        private final List<Object> levels = new ArrayList<>();
        private volatile Throwable error;

        void start() throws Exception {
            for (World world : Bukkit.getWorlds()) {
                Object level = call(world, "getHandle");
                levels.add(level);
                Object manager = field(call(level, "moonrise$getChunkTaskScheduler"), "chunkHolderManager");
                Map<Long, List<Object>> groups = new HashMap<>();
                for (Object holder : (Collection<?>) call(manager, "getChunkHolders")) {
                    long x = (int) field(holder, "chunkX") >> GROUP_SHIFT;
                    long z = (int) field(holder, "chunkZ") >> GROUP_SHIFT;
                    groups.computeIfAbsent(x << 32 | z & 0xffffffffL, k -> new ArrayList<>()).add(holder);
                }
                int n = 0;
                for (List<Object> group : groups.values()) {
                    Object first = group.get(0);
                    left.incrementAndGet();
                    Bukkit.getRegionScheduler().runDelayed(WSPanelSave.this, world, (int) field(first, "chunkX"),
                        (int) field(first, "chunkZ"), task -> part(() -> save(group)), 1 + n++ / GROUPS_PER_TICK);
                }
                // What this very thread owns: time, weather, maps, raids.
                Method data = level.getClass().getMethod("saveLevelData", boolean.class);
                data.invoke(level, true);
            }
            for (Player player : Bukkit.getOnlinePlayers()) {
                left.incrementAndGet();
                if (player.getScheduler().run(WSPanelSave.this, task -> part(player::saveData), this::done) == null) {
                    done(); // left meanwhile: saved as they did
                }
            }
            done();
        }

        private void save(List<Object> group) throws Exception {
            for (Object holder : group) {
                // One unloaded since was saved as it went.
                if (holder.getClass().getMethod("save", boolean.class).invoke(holder, false) != null) {
                    chunks.incrementAndGet();
                }
            }
        }

        private void part(Task task) {
            try {
                task.run();
            } catch (Throwable t) {
                error = t.getCause() != null ? t.getCause() : t;
            } finally {
                done();
            }
        }

        private void done() {
            if (left.decrementAndGet() == 0) {
                Bukkit.getAsyncScheduler().runNow(WSPanelSave.this, task -> flush());
            }
        }

        /** Waits until everything queued is in the files. */
        private void flush() {
            try {
                for (Object level : levels) {
                    Class<?> io = Class.forName("ca.spottedleaf.moonrise.patches.chunk_system.io.MoonriseRegionFileIO",
                        true, level.getClass().getClassLoader());
                    io.getMethod("flush", level.getClass()).invoke(null, level);
                    io.getMethod("flushRegionStorages", level.getClass()).invoke(null, level);
                }
                if (error != null) {
                    throw error;
                }
                state = "saved " + chunks.get();
            } catch (Throwable t) {
                fail(t.getCause() != null ? t.getCause() : t);
            }
        }
    }

    private interface Task {
        void run() throws Exception;
    }

    private static Object call(Object on, String method) throws Exception {
        Method m = on.getClass().getMethod(method);
        m.setAccessible(true);
        return m.invoke(on);
    }

    private static Object field(Object on, String name) throws Exception {
        Field f = on.getClass().getField(name);
        return f.get(on);
    }
}
