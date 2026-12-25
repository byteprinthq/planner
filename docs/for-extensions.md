# For other extensions

Planner shows what runs by itself on a server. Your extension can put its own times into that calendar, and can ask whether planned work is going on.
Nothing depends on Planner: without it your listener is never called, and the question is answered with no.

Copy [share/Planned.php](../share/Planned.php) into your extension and put your namespace in place of `__NAMESPACE__`.

## Your own times in the calendar

In `boot()` of your provider:

    Planned::show(function (\Planner\Entries $entries): void {
        $rows = DB::table('yours_plans')
            ->when($entries->servers() !== null, fn ($query) => $query->whereIn('server_id', $entries->servers()))
            ->whereBetween('runs_at', [$entries->from(), $entries->to() - 1])
            ->get(['id', 'server_id', 'name', 'runs_at']);
        foreach ($rows as $row) {
            $entries->add('yours', "plan-$row->id", $row->server_id, $row->name, $row->runs_at, minutes: 10, does: 'backup', right: 'ext.yours.view', page: 'yours');
        }
    });

You are called only when somebody opens a calendar, the list of what gets in each other's way, or a calendar address. One question to your table is enough.
Never ask once for each server: `servers()` is `null` for administrators and means every server there is.

| What `add()` takes | |
|---|---|
| `extension` | Your id. |
| `key` | The same for every time of the same thing, for example `plan-12`. Something that comes again is added once for each time. |
| `server` | The number of the server. Others than those asked for are left out. |
| `name` | Text in the language of the person; the panel has set the language already. At most 120 characters. Never markup. |
| `at` | Seconds since 1970. Before `from()` or from `to()` on it is left out. |
| `minutes` | How long it takes, 0 to 1440. Decides whether something else runs into it. |
| `does` | `backup`, `restart`, `stop`, `start`, `update`, `wipe`, `command`, `message`, `work` or `other`. The heavy ones are compared with everything else on that server and counted in the full hours of the machine. |
| `right` | Who sees it, for example `ext.yours.view`. Planner asks for the person who looks. **Always give it when not everybody of a server may know.** Without it, everybody who may open Planner there sees the entry. |
| `page` | Your page of the server, for example `yours`. The entry then leads there. |

Never put into `name` what your own page would hide: the text of a command, an address, a key.

If your listener throws, your own entries are missing and everything else stays. More than 20,000 entries in one answer are left out.

## Is planned work going on

    if (Planned::working($server->id)) {
        return; // Come back later.
    }

True from the first step of a planned work until it is over at this server, also while it is held and somebody has to look. Ask right before you stop, start,
restart or change a server by yourself. Do not ask when a person pressed the button.

## What Planner reads without your help

From the panel: its schedules. From Byteprint: rules with a time of Automation, plans of Backups Plus, wipes of Tools for Rust and Saves, planned things
of Tools for Project Zomboid, Terraria and Tools for ARK, and planned work in News. These are shown and lead to the page of that extension; they are changed there.
