# Profiles, retention and erasure

Decision status: **retention deadline after seven days, physical deletion by the next
successful purge** and **share expiry capped at the oldest included run's deletion
deadline**. Sharing never extends retention.

## 1. What "no data kept unless selected" has to mean

A scored run cannot be computed without a server-side record: the event log *is* the
evidence, and `explain()` rebuilds the numbers from it rather than re-deriving them.
So "no data kept" cannot mean "no run exists on the server" while the run is in
progress.

The honest version is a **retention choice made at the end of the run**:

| Choice | What is stored | How long | Legal basis |
| --- | --- | --- | --- |
| Default, not selected | the run and its events, so the results page can be shown | **deadline 7 days after finalisation; removed by next successful purge** | necessary to deliver the requested result |
| "Add to my profile" | the browser remembers the run id; the server-side run is unchanged | **server run deadline 7 days after finalisation; browser-held id/history remains until removed locally** | consent |
| "Share with a link" | a pseudonymous token pointing at the selected runs | **up to 7 days, capped at the oldest run's deletion deadline** | consent |
| Demo (`#/demo`) | nothing at all — no store is ever touched | n/a | n/a |

Three consequences worth stating plainly:

- A run that is purged is **gone**. New share links are capped so they expire no
  later than the oldest selected run. Profile resolution returns structured
  diagnostics; the browser removes confirmed-missing IDs from active selection while
  keeping result history separate.
- The share token must be **opaque and unguessable**, not a run id. Run ids are
  already UUIDs, but a token should be independent so revoking it cannot be undone
  by guessing.
- Purging must be a real deletion of rows and events, not a hidden flag. A "deleted"
  run that still sits in a table is the exact failure this section exists to avoid.

## 2. Deletion versus the append-only log

This is the collision you asked about. `06` requires that a user can delete data.
The architecture says the event log is append-only and hash-chained, and that claim
is load-bearing: it is why a score can be replayed years later, and why tampering is
detectable.

A hash chain is a sequence where each event hashes the previous event's hash. That
has two properties that matter here:

1. You cannot remove an event from the middle without breaking every later link.
   `verifyChain()` would then report `broken_at` — **the same output it produces for
   deliberate tampering**. Deleting a user's data would look exactly like an attack.
2. The hash covers the payload. Changing a name or a timestamp *in place* also breaks
   the chain, for the same reason.

So there is no way to both "delete the content" and "keep the chain verifiable"
unless the two are separated. That gives three real options.

### Option A — Physical delete of the whole run

Delete the run row and all its events.

- Satisfies erasure completely and simply. Nothing left to leak.
- The chain for that run disappears; nobody can verify it, because there is nothing
  to verify. That is fine: erasure means the record no longer exists.
- Cost: the integrity claim becomes *"every run you hold is verifiable"* rather than
  *"every run ever scored is still here"*. The latter is stronger but is not
  compatible with erasure, and pretending otherwise is worse than choosing.
- Cost: any profile that included the run silently changes. Must be disclosed.
- Effort: small.

### Option B — Tombstone plus crypto-shred

Encrypt the payload fields of each run with a per-run key. On erasure, delete the
key. The hashes are computed over ciphertext, so the chain still verifies; the
content becomes unrecoverable.

- The only design that keeps *both* erasure and a verifiable chain.
- Cost: real work — per-run key generation, a key store, encryption at rest, and a
  key-destruction path that itself has to be audited.
- Cost: key loss and key deletion become indistinguishable accidents, so you need
  operational care that a single-host PHP app may not have.
- Effort: large.

### Option C — Delete the share token only

The run is kept; the public access is revoked.

- Fully satisfies "revocation of public share" and "expire by default".
- Does **not** satisfy "deletion of my data". It must be described as what it is:
  *you can remove public access at any time; full erasure is available on request.*
- Effort: small.

### Decision: Option A — physical delete of the run

Chosen. Implemented as `DELETE /v1/runs/{id}` → `RunService::delete()` →
`RunStore::delete()`, which removes the run row, its events and its board
selections, and returns how many events actually went so the confirmation is
truthful. MySQL deletes children first inside one transaction, so it works whether
or not the foreign keys cascade. There is no soft-delete flag.

What this buys, and what it costs:

- **Erasure is self-service and immediate.** No request, no waiting period, no
  discretion on our side. That is stronger than the "on request" variant and it is
  why the consent text below can promise deletion rather than offer it.
- **The integrity claim narrows truthfully** to *"every run you hold is verifiable"*.
  It cannot be *"every run ever scored is still here"*, because erasure and
  permanent retention are opposites. The acceptance record says so rather than
  leaving the stronger claim implied.
- **A deleted run cannot be verified — because it no longer exists.** The
  confirmation says exactly that, so nobody later reads a 404 as data loss.
- **Profiles recompute.** A profile that included the erased run changes, so profiles
  must be labelled "recomputed from N scenarios" and never presented as a fixed
  historical figure.
- **Possession of the run id is the capability.** Run ids are random UUIDs and no
  endpoint lists them, so this is the same bearer model as a share link. It is
  stated in the API docblock and in the consent text, not left implicit.

Two follow-ups this creates:

1. **Grants.** Least privilege now needs `DELETE` on `runs`, `run_events` and
   `run_board`, not just `INSERT`/`SELECT`. Verify that on the host alongside the
   MySQL seam.
2. **Backups.** We do not exclude run tables from backups. The public notice assumes a 7-day
   backup rotation, which is a deployment fact that must be confirmed in cPanel/JetBackup before
   publication. If that rotation is real *and the daily purge is timely*, the intended ceiling is
   approximately 7 days live plus up to 7 days in backup, so a copy can exist for about 14 days.
   Because the purge is periodic and backups are host-controlled, the application cannot guarantee
   that exact worst case itself. If weekly/monthly copies survive longer, the notice must be
   revised rather than silently overclaiming. "Not recoverable" is true of every interface we offer
   and false of the backup until it rotates.


## 3. Consent and privacy wording — version 1 (SUPERSEDED)

> Superseded by version 2 in section 4, because v1 assumed Option C plus
> erasure-on-request. Kept rather than deleted: a governance document that silently
> rewrites its own history is not a governance document.

> **DRAFT — NOT LEGAL ADVICE. Requires review by a qualified data-protection adviser
> before publication.** Items in [square brackets] are decisions only you can make.
> Written for the Greek/EU context of `boardsim.iliadis.net`.

Suggested placement: a panel on the results screen, shown *before* any "add to
profile" or "create share link" action, with both checkboxes unticked by default and
a plain "keep nothing" path that needs no action at all.

---

**Before you save anything**

BoardSim is a simulated decision-making exercise. Your score measures how your
choices compare with one published scoring policy — not your competence, and not your
suitability for any role. Nothing here is a psychological or employment assessment.

If you do nothing, the scenario you just completed is deleted within 24 hours.

You can choose two separate things, and each is optional:

☐ **Keep this in my profile.** Stores this scenario's result under a random profile
identifier held in this browser, so that three to five scenarios can be combined into
a profile. Kept until you delete it. No name, no email, no account.

☐ **Create a share link.** Creates an unguessable link that shows your profile to
anyone who has it. It stops working after **at most 7 days**, sooner if the oldest
selected result reaches its deletion deadline, and you can revoke it before then.

**What is stored:** the scenario identifier, your three choices, the board fields you
selected, the resulting dimension scores, the total, and the policy and content
versions used. If you create a share link, the link token and its expiry. The rate
limiter also keeps a SHA-256 digest derived from the client address and keyed to the
current one-minute window; rows from finished windows are swept opportunistically, and the plain
address is not stored. No device fingerprint,
advertising identifier or free text is stored — the board room does not accept free
text at all.

**What is not stored:** the five-minute challenge (nothing is saved), the pages you
viewed, and anything you typed outside the structured board fields.

**Who is responsible:** [LEGAL ENTITY], [ADDRESS], [CONTACT EMAIL], with details at
[PRIVACY URL]. Data protection officer, if appointed: [DPO CONTACT].

**Why we are allowed to process it:** to produce the result you asked for, and — only
if you tick a box above — on the basis of your consent, which you can withdraw at any
time by deleting your profile.

**Who else sees it:** only the hosting provider acting on our instructions
([HOST, COUNTRY]). Nothing is sold, and nothing is transferred outside the EU/EEA.

**Your rights:** you can ask for a copy, correction or deletion of what is held about
you, object to processing, or withdraw consent, at [PRIVACY URL] or
[CONTACT EMAIL]. You can complain to the Hellenic Data Protection Authority
(dpa.gr). Because profiles are pseudonymous, we may need the profile identifier from
your browser to find your data — it is shown on your profile page for exactly that
reason.


## 4. Consent and privacy wording — version 3 (decision A + 7-day deadline)

> **DRAFT — NOT LEGAL ADVICE. Requires review by a qualified data-protection adviser
> before publication.** Items in [square brackets] are yours to fill. Supersedes
> version 1: deletion is now self-service and permanent, and the text says so.

Suggested placement: a results-screen panel shown *before* any "add to profile" or
"create share link" action, both boxes unticked by default, with "keep nothing" as
the path that needs no action.

---

**Before you save anything**

BoardSim is a simulated decision-making exercise. Your score measures how your
choices compare with one published scoring policy — not your competence, and not your
suitability for any role. Nothing here is a psychological or employment assessment,
and no automated decision is made about you.

**If you do nothing, the scenario you just completed reaches its deletion deadline 7 days after
you finish it and is physically removed by the next successful purge.**

Seven days is the retention deadline for the live system: a run, and the link that shares it.
Physical deletion is performed by a periodic purge, so removal occurs at the next successful purge
after the deadline rather than exactly at it. **Backups are the exception:** we do not exclude these
tables from backups, so a deleted run may survive inside a backup until that backup rotates. The
often-quoted **14-day** figure is an operational target that assumes timely purge and approximately
7-day backup rotation. Backup copies are never served through the application and are not selectively
restored into it, but a full disaster-recovery restore can reintroduce records as they existed when
the backup was taken.

You can choose two separate things, and each is optional:

☐ **Keep this in my profile.** Stores this scenario's run identifier in this browser,
so three to five scenarios can be combined into a profile. No name, no email, no account.

**Each result still reaches its deletion deadline 7 days after you finish it**, even when it is in your
profile. A profile needs three to five scenarios, so it has to be completed inside
that week — the profile page shows how many days you have left on your oldest result.
If a result expires, profile resolution reports it as missing and the browser removes
it from active profile selection. Remembered history is separate from the bounded
selection submitted to the API.

☐ **Create a share link.** Creates an unguessable link that shows your profile to
anyone who has it. It stops working after **at most 7 days** and never later than
the oldest selected result. Sharing does not restart or extend retention.

**You can delete any result yourself, immediately and permanently.** The results page
has a delete button. It removes the run, your three decisions and your board
selections from our server. It is not hidden or flagged — it is gone. We cannot restore
it from the live system, and we will not restore it on request. A copy may remain inside a
backup until that backup rotates. The 7-day rotation and roughly 14-day total are operational
targets to confirm with the host, not guarantees the application can enforce. Backup copies are not
used in ordinary product operation and are not recoverable through any interface we offer; a full
disaster-recovery restore can nevertheless reintroduce the backup-time state.

Because the record is gone, a deleted result can no longer be opened or checked.
That is not a fault: it is what deletion means. Deleting from the result page also
removes the run from this browser's history and active profile selection.

**One thing to be aware of:** your result lives at a web address that contains its
run identifier. Anyone you give that address to can open the result **and delete it**.
Treat it like a document link. Share links are separate, last at most 7 days (and no
later than the oldest run deadline), and can be revoked without deleting anything.
The browser manages one active share token. Creating a replacement revokes the old
link first. “Forget everything” also revokes the active link before clearing local
history and selection; if revocation fails, local state is retained so it can retry.

**What is stored:** the scenario identifier, your three choices, the board fields you
selected, the dimension scores, the total, and the policy and content versions used.
If you create a share link, the server stores the token only as a hash, together with
the selected run identifiers and its creation, expiry and revocation timestamps. The application rate
limiter also keeps a SHA-256 digest derived from the client address for the current
one-minute window; it does not store the plain address. No device fingerprint,
advertising identifier or free text is stored — the board room does not accept free
text at all.

**What is never stored:** the five-minute challenge (nothing is saved), the pages you
viewed, and anything typed outside the structured board fields.

**Who is responsible:** [LEGAL ENTITY], [ADDRESS], [CONTACT EMAIL], with details at
[PRIVACY URL]. Data protection officer, if appointed: [DPO CONTACT].

**Why we are allowed to process it:** to produce the result you asked for, and — only
if you tick a box — on the basis of your consent. You can withdraw consent at any
time by deleting the result or the profile.

**Who else sees it:** only the hosting provider acting on our instructions
([HOST, COUNTRY]). Nothing is sold, and nothing is transferred outside the EU/EEA.

**Your rights:** copy, correction, deletion, objection, and withdrawal of consent, at
[PRIVACY URL] or [CONTACT EMAIL]. Since deletion is built in, most requests are
unnecessary — use the delete button and it happens now. You can complain to the
Hellenic Data Protection Authority (dpa.gr). Because profiles are pseudonymous we may
need the run identifiers stored in your browser to find your data; the profile export and the
browser-held history contain those identifiers for exactly that reason.

---

### What the adviser still needs to settle

1. **Legal entity, address, contact and a privacy URL that resolves.**
2. **Backup rotation is 7 days — confirm the mechanism matches the sentence.** The text now treats
   14 days as an operational target, not an application-enforced guarantee. That target is only
   plausible if the purge is timely and rotation actually discards the oldest set on a 7-day cycle.
   If your provider
   keeps weekly *and* monthly sets, the honest number is longer and the text has to say so.
3. **Whether 7 days is right, or merely cautious.** A week is a demanding ceiling for
   a three-to-five-scenario profile; it is defensible on minimisation and awkward for
   anyone using this in a workshop spread over a month. The generated deployment cron includes
   `bin/purge.php`, and stamped deployments expose migrate/purge/verify heartbeats at
   `/v1/health` under `deployment.scheduler`.
4. **Whether consent is the right basis** for the profile, or whether it is necessary
   to provide the service the user asked for.
5. **Record of processing** and the purge job's audit trail — documents, not code.
6. **Whether a storage banner is needed** for the profile identifier. It is strictly
   functional and holds only an opaque id, but that is the adviser's call.

### One consequence to accept deliberately

With Option A, someone who holds a result address can erase that result. That is the
honest cost of a bearer-capability model with no accounts, and the text above does not
hide it. If you would rather that copying a result address *not* confer deletion, the
fix is the same layer the profile already needs — an owner token in the browser,
checked on `DELETE` — and it should be added when the profile ships, not before.

**Automated decisions:** none are made about you. The score is arithmetic over a
published policy. It decides nothing, is not transmitted to an employer by the
application, and carries no legal or similarly significant effect. Any sharing is
initiated by the participant, and the score is not validated for employment decisions.
