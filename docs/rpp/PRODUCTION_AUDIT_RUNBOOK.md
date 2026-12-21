# Production RPP Audit — Runbook

Companion to `production-audit.sql`.

**This script is read-only.** It contains exactly **15 statements and all 15 are
`SELECT`**. There is no `INSERT`, `UPDATE`, `DELETE`, `DROP`, `TRUNCATE`, `ALTER`,
`CREATE`, `REPLACE`, `GRANT`, `REVOKE`, `LOCK`, `RENAME`, `CALL` or `LOAD` anywhere
in it, inside a comment or out. Verify that yourself before running it (command
below).

---

## Before you run it

1. **Use a read-only database account** if one exists. The script does not need write
   access and should not be given it.
2. Run it against a **replica** if you have one. It is safe on the primary, but some
   of the counts scan large tables.
3. Nothing in the output is a customer credential. Output does include team, league
   and player **ids and names** — treat the result file as customer data and do not
   paste it into a public channel.

### Verify it is read-only yourself

```bash
sed 's/--.*$//' docs/rpp/production-audit.sql \
  | grep -inwE 'INSERT|UPDATE|DELETE|DROP|TRUNCATE|ALTER|CREATE|REPLACE|GRANT|REVOKE|LOCK|RENAME|CALL|LOAD' \
  && echo "STOP — write keyword found" || echo "OK — read-only"
```

Expected: `OK — read-only`.

---

## Running it

```bash
mysql -h <host> -u <readonly_user> -p <database> \
  --table < docs/rpp/production-audit.sql \
  > rpp-audit-$(date +%Y%m%d).txt
```

Add `-t` for aligned output. Expect it to take well under a minute.

Do **not** add `-f` / `--force`. If a statement errors you want to know.

---

## The 15 blocks and how to read them

Every block in the SQL file carries three annotations:

- **EXPECT** — the shape of a healthy result.
- **MEANS** — what a different result is telling you.
- **AT RISK** — what breaks for the customer if the result is bad.

| # | Block | Read it for |
|---|---|---|
| 1 | Feature flag state | Should be absent or `false` on first deploy. If it is `true` you have an RPP-enabled production and you must read section "If RPP is already on" below. |
| 2 | Leagues by stored RPP mode | How many leagues the coaches put into `with_rpp`. These resume when the flag is turned on. |
| 3 | Rating coverage, `team_players` | `ofp`-only vs `rpp`-only vs both vs neither. |
| 4 | Rating coverage, `practice_team_players` | Same, practice side. |
| 5 | Rating scale check | Every populated rating should be 0–10. Anything above 10 means someone entered a 0–100 value and the scale assumption is wrong. |
| 6 | `ofp`/`rpp` both-populated count | Locally this is **0**. If production has rows with both and they **disagree**, the fallback order matters — tell us. |
| 7 | Bench rows with no resolvable rating | The size of the data-entry gap. |
| 8 | Games that can never score | The production equivalent of our local "36 of 38". |
| 9 | Same, after the fallback | How many of those this release fixes. **The difference between 8 and 9 is the business value of the release.** |
| 10 | Group status distribution | Counts of `active` / `inactive` / `draft` / blank. Blank is Decision 4 in `BUSINESS_RULES_PENDING.md`. |
| 11 | Groups whose roster does not match their size | Groups that would be refused activation by the new guard. **Existing ones are not touched** — the guard only applies on save. |
| 12 | Leagues with no player count | Decision 5. |
| 13 | Group roster source split | How many groups draw from `practice_team_players` vs `team_players`. |
| 14 | Cross-team group references | Should be **0 rows**. Anything here is data that the new ownership guards will start refusing. |
| 15 | Orphaned bench rows | Bench entries pointing at roster rows that no longer exist. |

### The join everyone gets wrong

`offense_defense_players.player_id` points at **`team_players.id`**, not at
`team_players.player_id`. Joining on the wrong one silently returns nothing and makes
the data look worse than it is. The script uses the correct key throughout; if you
write your own query, use `team_players.id`.

---

## What to do with the results

**Block 5 shows ratings above 10** → stop and tell us. The entire 0–10 scale
assumption, and therefore the candidate calculations, would be wrong.

**Block 6 shows rows with both columns populated and disagreeing** → stop and tell
us. The fallback prefers `rpp`, which may be the wrong choice for that data.

**Block 14 returns rows** → the new ownership guards will refuse those requests after
deploy. Send us the rows before deploying.

**Block 9 ≈ block 8** → the release will not fix many games on production, and the
remaining gap is genuine missing data entry, not a software defect. That is still a
valid outcome; it just means the next step is data entry, not code.

**Everything else** is informational and feeds the decisions in
`BUSINESS_RULES_PENDING.md`.

---

## If RPP is already on in production

Block 1 returning `true` means the flag row already exists and is enabled. That
should not happen on a first deploy — the default is off and the migration does not
create the row.

If it does: do **not** flip it off blindly during business hours. Coaches mid-game
would see suggestions change under them. Schedule it, and tell us first.
