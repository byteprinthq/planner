# Planner

A calendar for your Pterodactyl game servers: every schedule, backup, restart and wipe in one place, a warning when two of them get in each other's way, and planned maintenance from the first warning to the check that the server is really up.

Made by [Zrzur](https://zrzur.com/), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The week of a server with its backups, restarts and planned work](art/page.webp)

    byp install https://github.com/byteprinthq/planner

## What you get

- **One calendar** as day, week, month or list: the panel's own schedules, rules with a time from Automation, plans of Backups Plus, wipes and planned things of
  the game extensions, planned work of News. In your own time zone, and 04:00 stays 04:00 when summer time begins or ends.
- **A sentence when two things collide:** "The backup at 04:00 runs into the restart at 04:05", with a better time you can take with one press. How long a backup
  takes is learned from the last backups of that server.
- **Schedules in plain words** instead of cron fields. Every day, on days of the week, every month, again and again. The cron line is still there for those who
  want it. Pause, leave out the next time, run now.
- **What ran,** how long it took, what failed and why.
- **Planned work:** warn the players, stop, make a backup, wait for you, start, check. It holds when something goes wrong, goes on after the panel was
  restarted, and never does a step twice.
- **A calendar address** for your own calendar program, with a secret you can renew.
- **For administrators:** all servers and machines, the hours that are too full, spreading backups and restarts evenly with a preview and a way back, and planned work for
  one server, many, or a whole machine.
- **Seven languages:** English, Arabic (from right to left), German, French, Spanish, Russian, Chinese.

## Every feature in pictures

### See when two things collide

Planner compares backups, restarts, stops, updates, wipes and planned work of a server for the next two weeks. Take the better time with one press, or leave it.

![A backup that runs into a restart, with another time as a proposal](art/conflict.webp)

### Look at the whole month

Green and red is what ran and whether it worked. What is still to come has its own colours.

![The month with what ran and what is to come](art/month.webp)

### Open one entry

What it does, when it comes again, and, once it ran, each step and how long it took. From here you leave out the next time or go to the page where it is changed.

![One entry with its steps and buttons](art/entry.webp)

### Read schedules like sentences

These are the schedules of the panel. What you change here is changed there too, and the other way around.

![The list of schedules in plain words](art/schedules.webp)

### Make a schedule without cron

Choose days and times. The next five times stand below while you choose.

![A new schedule on days of the week](art/schedule.webp)

### Plan maintenance

A ready plan or steps of your own. Planner knows how many games say something to everybody; for others you write the command yourself.

![A plan with its steps and the warnings for the players](art/work.webp)

### See where it is

What is done, what comes next, and what you can do. Calling it off starts the server again if the plan had stopped it.

![Planned work with its steps](art/works.webp)

### Look back

Everything that ran, with the reason when it failed.

![The history with a failed backup](art/past.webp)

### All servers at a glance

For administrators: how much of what on which day, for one machine or all.

![The calendar over all servers](art/everywhere.webp)

### Find the full hours and spread them

A backup of every server at 04:00 is a hard night for a machine. Planner shows such hours and moves schedules that have one time a day to quieter times, first as a preview. One press takes it back.

![The full hours of a machine and the choice for spreading](art/hours.webp)

### Work on a whole machine

Choose servers or machines, all at once or one after the other, and how many at the same time.

![New work for a whole machine](art/machine.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The calendar in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The calendar on a phone as a list">

## Install

    byp install https://github.com/byteprinthq/planner

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions.

The panel's scheduler and queue have to run, as in the panel's own Docker image. Without a queue the scheduler does planned work itself.

## Settings

Admin, Extensions, Planner:

| Setting | Default | What it does |
|---|---|---|
| People may plan work for their own servers | on | Off: only administrators plan work |
| Calendar addresses | on | Off: every address stops working at once |
| An hour is too full from | 4 | So many backups, restarts, starts, updates and wipes on one machine |
| Keep what ran for so many days | 90 | Older entries are deleted once a day |

## Rights

| Right | What it allows |
|---|---|
| `ext.planner.view` | Open Planner on a server and see the calendar |
| `ext.planner.work` | Plan work, begin it and call it off |

These never replace a right of the panel. Schedules need the panel's rights for schedules. A step needs the right for what it does: console, power, backups. The text of a command in planned work is
shown only to people who may use the console and see the server's schedules, and to whoever wrote it, because a command can hold a password. An
administrator who may look at servers but change none does not see it. All this is asked again at the moment something is done, so a right that was taken away counts at once, also for work planned
long before. Administrators and the owner of a server may always.

A key of the panel's API can do what its person can, except get a calendar address.

## Planned work, exactly

- The warnings go into the console of the game at the minutes you choose. People of the server are told by e-mail or through
  [Zrzur Bot](https://github.com/byteprinthq/zrzurbot) if you want, when it is planned, moved, called off and over. With News, administrators can also put up a note.
- A server that was off before stays off afterwards.
- "Check that it runs" counts only when the server has stayed on for a minute.
- A backup step waits until the backup is finished.
- If something fails, the work is held at that server. You try the step again, leave it out, or call the work off.
- If the machine does not answer, Planner waits 15 minutes before it holds.
- If the panel could not begin within half an hour of the planned time, it does not begin by itself any more and asks you.
- While it goes on, schedules of the panel for these servers are left out from the minute it begins, if you leave that switch on. That is so as long
  as it goes on, also while it is held and waits for you: a work that waits for days keeps its servers without their schedules for days. A work that
  never began, because its time was missed, leaves nothing out. The calendar shows what is kept out as held back, and the calendar address leaves it
  out. When a work that has begun is held for a day, whoever planned it is told once more.

## With other extensions

Planner reads times of Automation, Backups Plus, Tools for Rust, Saves, Tools for Project Zomboid, Terraria, Tools for ARK and News when they are installed. They are changed on their own pages; the entry leads there.
Your own extension can put its times into the calendar too: [docs/for-extensions.md](docs/for-extensions.md).

With [Plans](https://github.com/byteprinthq/plans) you close Planner for some eggs or servers, set how much work may be planned at once for a server, and whether there are calendar addresses. Without Plans nothing changes.

## What leaves your panel

E-mails through the mail settings of the panel, and messages through Zrzur Bot when it is installed. Whoever has a calendar address can read the calendar behind it. Otherwise nothing: Planner talks to your own machines only.

## Weight

Measured with 500 servers and 5,000 schedules on a busy test server. The scheduler asks the database one short question a minute, and nothing else happens while nothing is due.

| | Time | Questions to the database |
|---|---|---|
| Once a minute, nothing due | 1 ms | 1 |
| One server, a month | 40 to 190 ms | 12 |
| All servers, a day | 0.3 to 0.7 s | 6 |
| All servers, full hours | 0.5 to 0.7 s | 6 |
| All servers, a month | 2.2 to 3.3 s | 6 |

Spreading moved 979 backups and restarts from 500 at one minute to 22 at most.

## Limits

- The panel starts schedules within a minute, never to the second.
- What comes more than a few times a day is named above the calendar instead of filling it.
- The panel knows one cron line for a schedule. Times with different minutes, such as 04:05 and 16:30, need two schedules.
- Spreading moves only schedules with one time a day, and leaves alone what somebody changed after the preview.
- History begins when Planner is installed.
- The fields for date and time are the browser's own and look the way the browser is set.
- A note in News is general and names no command and no title, because everybody of a server reads it.

## Not tried

- Reading the calendar address with a calendar program such as those on phones. A browser and our tests read it.
- Players seeing the warning in a game. The command reached the console of a real server, nobody was playing.
- E-mail through a real mail provider, and a message through a real Zrzur Bot in a chat.
- More than one real machine. The 500 servers of the measurement were entries in the database, spread over machines that do not exist.
- A screen reader. Names and roles are there for it, and tabs and dialogs were used with the keyboard.
- Browsers other than Chromium.

## Remove it

    byp remove planner

The schedules stay as they are: they belong to the panel. Those you made in another time zone than the panel's go on by their cron line, so they move by an hour at the next change of summer time. The history, planned work and calendar addresses are deleted.

When you switched Planner off first, the panel does not tell it that it is being removed. Then its tables stay: switch it on again before you remove it, or delete by hand the tables that begin
with `plnr_`, and in `migrations` the row that ends in `create_plnr_tables`. Switched off, Planner shows and does nothing and keeps everything. Planned work whose time passes meanwhile does not begin by itself later.

## Build it yourself

    byp dev

Tests: `bash tests/run.sh <panel container>` on a panel made for tests, never on one people use. With the names of two of its servers it also tries planned work on a real Wings, and `tests/real.sh`
restarts the panel in the middle of one.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
