# RPP — Decisions We Need From You

Everything in this file is a **product decision**, not a bug. Each one was found
during the work; none can be answered from the code, the database, or any existing
document, because the rule was never written down.

Nothing here has been changed in the product. The code sits at the current behaviour
until you choose.

Please answer each one with a yes/no or a pick. Written for whoever owns the
product's scoring rules — no engineering background assumed.

---

## Decision 1 — Should a play that we are likely to LOSE rank above one we are likely to win?

**Today it does.**

Ratings run 0 to 10. The engine compares our offensive player against their
defensive player and produces a score. Higher score = shown higher in the
suggestions list.

The current sum squares the gap, which throws away the direction of the gap:

| Situation | Our player | Their player | Score today |
|---|---|---|---|
| We are much stronger | 9 | 3 | **12.0** |
| **We are much weaker** | 3 | 9 | **4.0** |
| We are slightly stronger | 6 | 5 | **0.2** |
| We are slightly weaker | 5 | 6 | 0.17 |
| Evenly matched | 5 | 5 | 0.0 |
| We have no rating for their player | 5 | 0 | **0.0** |

Read the bolded rows together. A play where our man is rated **3 against a 9** scores
**4.0**. A play where our man is rated **6 against a 5** scores **0.2**. The bad
matchup is recommended **twenty times more strongly** than the good one.

### Your options

**A. Leave it as is.** Zero risk, zero work. The ranking stays wrong in the way
described above.

**B. Signed difference** — `our rating − their rating`. Simple and readable.

| Situation | 9 v 3 | 3 v 9 | 6 v 5 | 5 v 6 | 5 v 5 |
|---|---|---|---|---|---|
| Score | **+6** | **−6** | **+1** | **−1** | 0 |

**C. Signed, with big gaps weighted more** — keeps the "a blowout mismatch matters
more than a slight edge" idea, but keeps the direction.

| Situation | 9 v 3 | 3 v 9 | 6 v 5 | 5 v 6 |
|---|---|---|---|---|
| Score | **+12** | **−12** | **+0.2** | **−0.2** |

> **If you pick B or C, four other things must change with it**, because they all
> assume the score is never negative:
> 1. Suggestion sorting (highest first) — would need to still mean "best for us".
> 2. The scoreboard display — would need to show a minus sign sensibly.
> 3. Any threshold that treats "0" as "no data" — a real score of 0 would collide
>    with it.
> 4. The recommendation copy shown to the coach.
>
> This is why we have not changed it. It is a connected change, not a one-line fix.

### Also: what should happen when we have no rating for the opposing player?

Today the score is forced to **0**, which puts the play at the bottom as if it were a
terrible matchup. The original author's own note in the code reads
*"or 1, depending on your game logic"* — so this was never settled.

Options: **(i)** leave at 0, **(ii)** treat the play as unrated and show it
separately, **(iii)** assume an average opponent (5) and score normally.

We have already built **(ii)** as a display: plays with no usable rating now read
`Score : no rating data` instead of `Score : 0`. Say the word if you want (i) or
(iii) instead.

---

## Decision 2 — How should a GROUP's rating be calculated?

A group is a set of players (a personnel package). You asked for a rating for the
group as a whole. There is no existing rule.

Worked on real data from the one game in our database that has rated players on both
sides:

| Group | Players | All rated? | Sum of ratings | Average |
|---|---|---|---|---|
| Group #78 (offense) | 7 | yes | 42 | **6.00** |
| Group #79 (defense) | 7 | yes | 30 | **4.29** |

### Your options

**A. Average (what we built, and what we recommend).** 42 ÷ 7 = **6.00**. Stays on
the same 0–10 scale as a single player, so a coach reads it the same way. A 7-man
group and an 11-man group are directly comparable.

**B. Sum.** 42 for the offense group. The problem: a 11-man group would score ~66 and
a 7-man group ~42 purely because it has more people, even if its players are worse.
Not comparable across group sizes.

**C. Run the play-level formula over just the group's members.** We tested this. It
**does not work** — a group holds one side of the ball, so one side of the comparison
is always empty. It produced 0 for the offense group. Ruled out on evidence.

### If you pick A, three sub-questions

**2a. A group where only some players are rated.** Group of 11, only 6 have ratings,
those six average 7.0.

- Report **7.0** and label it "6 of 11 rated"? (what we built)
- Or refuse to show a number until all 11 are rated?

We currently report the number **plus** `rated_players`, `assigned_players` and a
coverage percentage, and we never describe a partly-rated group as fully rated.

**2b. A player genuinely rated 0 vs a player with no rating.** These are now
different things in the code. A 0 counts toward the average; a missing rating does
not. Confirm that is what you want.

**2c. A group with nobody rated.** We return "insufficient data" rather than 0.
Confirm.

---

## Decision 3 — The group-vs-group matchup number

If Decision 2 lands on averages, the natural matchup number is:

> **our group's average − their group's average**

Using the two real groups above: **6.00 − 4.29 = +1.71**, meaning our offense group
is moderately favoured. Range is −10 (hopeless) to +10 (total mismatch our way), with
0 meaning even.

This is written and tested but **switched off**. It inherits the same four
consumer problems listed under Decision 1, since it too can go negative.

---

## Decision 4 — The 10 groups with no status

Ten existing groups have a blank status. Historically the save code read blank as
"active" and the list filter read blank as "not active" — which is part of why groups
appeared to vanish.

We have **not** rewritten those rows, because changing a customer's saved data
without being asked is not ours to do. They now display as **"No status set"** and
are visible under the new **All** tab.

**Decide:** should they become `active`, become `inactive`, or stay blank?

---

## Decision 5 — Leagues with no player count

Some leagues do not record whether they are 11-a-side or 12-a-side. The roster-full
check needs that number.

**Decide:** when it is missing, should the system assume **11** or **12**?

---

## Decision 6 — Should we copy the old `ofp` ratings into `rpp`?

Background: the rating column was renamed from `ofp` to `rpp` in January 2026 and the
old values were never copied across. 803 roster players still have a rating **only**
in the old column, and 135 of them are sitting in games that score zero today.

We fixed this **by reading both columns**, so nothing is lost and no data was
touched. That is the safe answer and it is already live in this branch.

The alternative is a one-off database update copying `ofp` into `rpp` where `rpp` is
empty, and then dropping the fallback. That is faster at runtime but it **writes to
customer data**, so we have not done it and will not without an explicit instruction.

**Decide:** keep the fallback (recommended), or authorise the one-off copy?

---

## Summary table

| # | Decision | Our recommendation | Blocking release? |
|---|---|---|---|
| 1 | Scoring curve + direction | Option B, with the four consumer changes | **No** — current behaviour retained |
| 1b | No opponent rating | Already built: show "no rating data" | No |
| 2 | Group rating method | **Average** | No — switched off |
| 2a | Partly-rated groups | Show the number + coverage | No |
| 3 | Group matchup number | Signed difference of averages | No — switched off |
| 4 | 10 blank-status groups | Your call; we changed nothing | No |
| 5 | Default player count | Your call | No |
| 6 | Copy `ofp` → `rpp` | Keep the fallback | No |

**None of these block the release.** Everything shipping keeps today's behaviour or
makes it more correct; every open question is behind a switch that is off.
