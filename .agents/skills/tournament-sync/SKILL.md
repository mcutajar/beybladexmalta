---
name: tournament-sync
description: Find the Beyblade X tournaments that Gamebreaker and GamesPlus have run on Challonge but the league has not imported yet, and import them into production, then record them in repeat.sh. Use only when the user asks to sync, check for or import new or missing tournaments, or invokes /tournament-sync. Not for changing how imports work; that is the challonge-import skill.
---

# Syncing tournaments from Challonge

Run this only when asked. It writes to the **production** database, so every
step that writes says so, and every question about a blader goes to the user
before anything is imported. Read the `challonge-import` skill first: its rules
bind every step here, especially that a Challonge display name is never turned
into a blader.

## 0. Preconditions: stop if either fails

1. **The fetcher can read Challonge.** From a worktree with its dev stack up
   (see `dev-stack`):

   ```bash
   make console ARGS="app:challonge-smoke"
   ```

   If it fails, stop. Nothing can be imported until the fetcher reads the page
   again; issue #137 is the record of the December 2026 break. Say so and list
   what you found in step 1 anyway.
2. **Production's ledger is already in `repeat.sh`.** Production appends to
   `var/log/command_ledger.sh` in the **main checkout** (it is mounted there),
   and `repeat.sh` on `main` is the copy in git. Compare the tail of the one with
   the tail of the other. If production has lines `main` lacks, record those
   first (step 5) so the rest of this sync starts from a known state.

## 1. Find what is missing

The league's organisers publish on two Challonge pages. Both return **403** to
anything but a browser, so read them in the built-in browser, not with `curl`:

| Organiser | Page | How to read it |
| --- | --- | --- |
| Gamebreaker | `https://challonge.com/users/gamebreakermlt/tournaments` | A server-rendered table, paged `?page=2…`. Read every row's link, type, entrant count and created date. |
| GamesPlus | `https://challonge.com/communities/0f3ac8636da385976d1b74d2` | Rendered by script. Its data comes from `/api/iris/community/tournaments.json?page=N&sort=-completed_at&filters[]=complete&community_id=0f3ac8636da385976d1b74d2`; fetch that from the page's own tab and page until `data` is empty. It carries `url` (the slug), `state`, `completed_at`, `participants_count` and the format. |

Decline the cookie banner's non-essential options; never accept it on the
user's behalf.

A bracket is **imported** when its slug appears in `repeat.sh` on `main`, in any
URL spelling: `challonge.com/<slug>`, `challonge.com/vi/<slug>`,
`Challonge.com/<slug>` and a subdomain all occur. Compare by slug, not by URL.

A bracket is a **candidate** when all of these hold:

- the game is Beyblade X;
- it is finished (`complete` on the GamesPlus feed; for Gamebreaker the module
  page or the preview says so);
- it was held on or after **20 June 2026**, the first event the league counts;
- it is not imported, and not in the skip list below.

**Skip list**: brackets deliberately not imported. Add to it when the user
rules one out, with the reason:

| Slug | Why |
| --- | --- |
| `iivmiguq` | Gamebreaker 27 Jun 2026: two entrants, a test bracket. `wc0vkczl` is that evening's event. |
| `aczzj5y5` | GamesPlus 29 Nov 2026: left in the group stage; `wqta78ol` is that evening's event. |
| `fs943zb4` | Gamebreaker 5 Dec 2026: left in the group stage; `p6hf8v1m` is that evening's event. |

**Kids' events** (GamesPlus "Kids" / "Under 12", Swiss, usually the day before
the Sunday event) are candidates like any other, and are **always imported
`--unranked`**, even while a season is running: the user decided this on 14
December 2026. Title them `Gamesplus Kids MM-DD`. Five were outstanding then:
`5efuwzb6` (11 Jul), `15lv40gl` (12 Sep), `6venzftk` (3 Oct), `pgdf9rfo`
(7 Nov) and `n6rqsoal` (5 Dec).

Report the candidates as a table (date, organiser, slug, format, entrants)
before going further.

## 2. Decide scored or unranked

Every import names exactly one of `--season=<slug>` or `--unranked`; omitting
both is an error by design. Seasons are created by `app:create-season` lines in
`repeat.sh`, and seasons have no end date in the data, so **whether a season is
running is the user's call**. Ask unless they have said. As of December 2026
there is none: Season 1's last scored event was 4 November 2026, and everything
since is imported `--unranked`. Kids' events are unranked whatever the season.

An unranked event awards no points and writes no `TournamentResult` rows; its
matches are still archived and count towards records.

## 3. Resolve every name, asking the user

Bring the worktree's dev stack in line with production first: `make db-reset`
replays `repeat.sh`, which step 0 made equal to production.

For each candidate, oldest first, open `/admin/import` on the dev stack (see
`dev-stack` for the port), paste the bracket URL and read the preview. The
preview writes nothing and needs no passphrase. It lists:

- the **finishing order**, read from the bracket's standings;
- every **display name the league cannot read**, each with either a suggestion
  (an existing blader it is close to) or nothing close.

**Ask the user about every one of those names**, gathered into one question
per bracket, or one for the whole sync when that is shorter. Give each name the
bracket spelled, the suggestion if any, and the choices: *this existing blader*,
*a new blader called …*, or *not a person* (e.g. `bye`). Never accept a
suggestion yourself: about one in four is a different person (`Steve V.` is not
`Steve`).

A **2v2 event** is refused by the preview and imported from a roster instead.
Ask the user who was in each team; a team nobody can name is entered
**unclaimed** (`team name:` with nothing after the colon) and can be claimed
later with `app:team claim`.

## 4. Import into production

Production runs from the **main checkout**, never a worktree. Every command
names its compose file and both env files. A bare `docker compose` there merges
the dev override over production (see `AGENTS.md`):

```bash
cd /Users/matthew/Code/beybladexmalta
PROD="docker compose --env-file .env --env-file .env.local -f compose.yaml exec -T php php bin/console"
```

For each bracket, in date order, using the user's answers:

1. `$PROD app:create-blader '<Name>'` for each new blader;
2. `$PROD app:alias add '<Blader>' '<Challonge spelling>'` for each spelling
   the user matched to an existing blader;
3. write the placement file to `var/data/imports/<YYYY-MM-DD>-<title-slug>.txt`
   in the main checkout: one blader per line, in the bracket's finishing order,
   every entrant, by their name **as the league records it**. For a 2v2 it is
   the roster, `team: blader + blader`. Every name in it must already resolve,
   or `app:import-tournament` will invent a blader for it;
4. `$PROD app:import-tournament '<Title>' '<YYYY-MM-DD>' '/app/var/data/imports/<file>.txt' --unranked --challonge='https://challonge.com/<slug>'`
   (`--season='<slug>'` instead when scored; add `--team` for a 2v2,
   `--knockout='<Blader>'` only when scored and the bracket had a cut). It
   fetches the bracket, writes `var/data/challonge/<slug>.json`, archives it and
   appends the ledger line, all in one transaction;
5. `$PROD app:archive-challonge '<slug>'` for a 1v1 bracket. Archiving twice
   writes the same rows, and it keeps the replay line shape of earlier events.

Titles follow the existing pattern: `Gamebreaker MM-DD`, `Gamesplus MM-DD`, with
a distinguishing word where two events share a date (`Gamebreaker Playcon 1v1
11-21`, `Gamesplus CX Only 10-25`). The date is when the event was held, which
for a GamesPlus Friday event is not the Sunday it is filed near.

`app:import-tournament` has **no duplicate guard**. Check the slug once more
against `repeat.sh` and the production ledger immediately before each import.
A second import doubles the evening and has to be undone by hand.

Then open each new tournament page on the live site and check the entrants and
the unranked notice.

## 5. Record it in git

Production's writes now exist only in the main checkout's untracked files and
its ledger. Put them on `main` through a PR from a worktree:

1. copy the new `var/data/imports/*.txt` and `var/data/challonge/*.json` from
   the main checkout;
2. append production's new ledger lines to `repeat.sh`, verbatim and in order;
3. `make check`, then a PR whose commit subject is
   `data(results): record tournament results through <Month D>`. The subject is
   published in the changelog;
4. rebase-merge once CI passes. Then the main checkout's untracked copies are
   identical to `main` and can be removed before `git pull`.

## 6. Report

End with: what was imported (title, date, slug, entrants), the bladers and
aliases created on the user's word, anything skipped and why, and the PR.
