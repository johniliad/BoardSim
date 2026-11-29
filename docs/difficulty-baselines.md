# Difficulty baselines and portfolio aggregation

Two artefacts are measured separately and never merged:

- the **leadership** baseline (seven board fields), which is the one compared to the
  published oracle in `09_REPLAY_REPORT.md`;
- the **executive** baseline (four board fields), which has its own distribution.

Both are produced by `bin/enumerate.php --difficulty=<view>` over the current
ruleset/content 1.3.2 with difficulty projection 1.0.0: 14 scenarios × 27 stage paths ×
3 risk appetites × 2 board extremes. The reports are
`reports/enumeration-1.3.2-leadership.json` and
`reports/enumeration-1.3.2-executive.json`.

## Measured enumerations

| View | Board fields | Runs | Min | Max | Mean | Always-A spread |
| --- | --- | --- | --- | --- | --- | --- |
| leadership | 7 | 2268 | 61 | 79 | 70.7800 | 9.78 |
| executive | 4 | 2268 | 61 | 79 | 70.4431 | 9.71 |

Mean-by-number-of-A-choices, which is where the projection shows up:

| A choices | Runs | Leadership mean | Executive mean | Difference |
| --- | --- | --- | --- | --- |
| 0 | 672 | 67.51 | 67.19 | −0.32 |
| 1 | 1008 | 70.78 | 70.46 | −0.32 |
| 2 | 504 | 74.05 | 73.67 | −0.38 |
| 3 | 84 | 77.29 | 76.90 | −0.39 |

Every bucket shifts down. Both views replay byte-identically, and the executive
enumeration satisfies the same structural checks as the leadership one (path
coverage, stage monotonicity, guard behaviour).

### Why the maxima coincide at 79

The executive view drops exactly three board rules — the substantiation tests for
board impact, uncertainty and residual risk. Each is a `+2` delta, and the weights
are BI 12, RJ 14, RE 7. When those fields are substantiated, the pre-rounding
numerator therefore differs by `2 × (12 + 14 + 7) = 66` hundredths. When they are
declined, they fire in neither view and the numerator difference is zero; the
enumeration deliberately contains both board extremes.

`bin/verify-api.php` asserts this exactly: for BS-001 A,A,A with a fully
substantiated board, leadership numerator 7753 → score 78, executive numerator
7687 → score 77, delta 66.

Sixty-six hundredths is less than one point, and the final half-up rounding step
absorbs it in most cases. In the measured corpus the leadership numerator is higher
by 66 in 1,134 full-board runs, equal in the 1,134 no-substantiation runs, and the
final integer score is equal in 1,504 of 2,268 paired runs and one point higher for
leadership in 764. So the honest statement is:

> The executive ceiling is strictly lower in exact arithmetic, but after the one
> permitted rounding step the corpus maximum coincides at 79 for both views. The
> effect is systematic and visible in the mean (−0.3369) and in every A-count
> bucket, not in the extremes.

A claim that "executive tops out below leadership" would be wrong about the
extremes across a corpus, and marginally-sampled extremes are exactly the kind of
number that invites over-reading. The per-path comparison is the defensible one.

## Portfolio aggregation

`src/Domain/Profile/ProfileAggregator.php`, exposed at `POST /v1/profiles` with
`{"run_ids": [...]}`.

Arithmetic follows `02_SCORING_MODEL.md` exactly:

- each reported dimension is the **unweighted** arithmetic mean of the run dimension
  scores, rounded half-up;
- the profile **overall** is `round_half_up(mean of the run overall scores)` — not the
  weighted mean of the aggregated dimensions, which would be a different and
  unratified number;
- the window is **3 to 5** completed scenarios.

Current segmentation. A segment key is
`policy_sha256 | content_sha256 | difficulty_views_sha256 | difficulty`. Scores
are not merged across different cryptographic identities in that key:

- a ruleset change moves the weights or the calibration;
- a content change moves option semantics;
- a difficulty change moves the board pack, and the 66-hundredths result above
  proves the two are not on one scale.

Behaviour at the edges:

| Condition | Status | Aggregate |
| --- | --- | --- |
| 3–5 runs in a segment | `eligible` | produced |
| fewer than 3 | `insufficient` | `null` — no number is fabricated |
| more than 5 | `over_window` | `null` — the caller must choose which runs |
| run not finalized | diagnostic: `unfinished_run_ids` | excluded |
| unknown run | diagnostic: `missing_run_ids` | excluded |
| empty list | 400 | — |
| more than 20 submitted run IDs | 400 | — |

The over-window case is refused rather than truncated because `02_SCORING_MODEL.md`
defines the window but not a selection rule for run six onwards. Picking "the most
recent five" would be an invented policy presented as arithmetic.

Coverage is always reported alongside the numbers: distinct scenarios, scenario IDs,
tracks, scenario versions and risk appetites. Repeated scenarios are allowed but
flagged — counting one scenario three times is legitimate practice, and it is also a
way to look more covered than you are, so it is stated rather than silently accepted.

Every response carries `merged_across_versions: false` and the governance flags
(`SIMULATION_ASSUMPTION`, `counsel_reviewed: false`,
`psychometrically_calibrated: false`), because a portfolio profile is the single
most likely artefact to be forwarded as if it were an assessment.

Demo runs are excluded by construction: the five-minute demo is public and
unscored, so it never reaches the run store.

The browser separates remembered result history from active profile selection.
Selection is capped at the API's 20-entry limit, and structured diagnostics identify
missing, unfinished and release-incompatible runs. Confirmed-missing IDs are removed
from active selection without discarding unrelated valid results.
