# Privacy (GDPR)

## Table of contents

- [Role of the bundle](#role-of-the-bundle)
- [Personal data held](#personal-data-held)
- [Erasure (Art. 17)](#erasure-art-17)
- [Export (Art. 15 / 20)](#export-art-15--20)
- [Purge of a ledger](#purge-of-a-ledger)
- [Free text](#free-text)
- [Errors, logs, events and audit](#errors-logs-events-and-audit)
- [Retention](#retention)
- [Host checklist](#host-checklist)

## Role of the bundle

SplitKit is a library inside your application: you are the controller (and your hosting the processor). The bundle
stores what your code passes to it and gives you the tools to answer access, portability and erasure requests. It
sends nothing anywhere.

## Personal data held

| Data | Where | Notes |
| --- | --- | --- |
| Member refs | `split_member.member_ref` | Your account or membership ids (pseudonymous on their own) |
| Member labels | `split_member.label` | Display names, optional (`null` if you keep names in your own tables) |
| Actor refs | `created_by`, `author`, `recorded_by`, `voided_by`, `split_idempotency.actor_ref` | Who did what |
| Free text | expense `label`, settlement `note`, `reason` / `void_reason`, `external_ref` | Typed by members |
| Amounts and dates | expenses, shares, settlements | Shared records of the group |

No e-mail address, IP address, device data or payment detail is stored.

## Erasure (Art. 17)

`SplitOperations::eraseMember(MemberRef, ?ActorRef)` (every ledger, one write unit per ledger, resumable) or
`eraseMemberInLedger()`; console: `nowo:split-kit:member:erase <memberRef> --yes --actor=<operator>`.

- `member_ref` becomes `erased:` + a fresh UUID v7 per ledger (unique, unlinkable), `label` becomes `NULL`, status
  `Erased`, `erased_at` set;
- every actor column equal to the member's actor ref (`created_by`, `author`, `recorded_by`, `voided_by`) gets the same
  pseudonym; pass `--actor-ref` when the member's actor id differs from its member ref;
- the member's idempotency records are deleted;
- **amounts, shares and settlements are unchanged** (Q-SPL-10): they are shared records the other members need to
  balance the group ("anonymised in shared entries needed to settle expenses"). The erased member keeps its balance;
  others can still record settlements with it (shown as a former member), but it cannot be a new payer or participant;
- a `MemberErasedEvent` carries the pseudonym only.

A run interrupted by a lock conflict reports what it did and exits 6; run it again to finish.

**What erasure does not reach** (your part of the request):

- ledgers where the person is **not a member**: actor columns there (for example corrections they made as a ledger
  manager or operator) keep their actor ref; erase or pseudonymise that actor in your own records, or map managers to
  non-personal actor ids;
- ledgers being purged (they disappear anyway);
- **free text** written by anyone that names the person (labels, notes, reasons): use `redactText()` on those facts;
- copies outside the bundle's tables: AuditKit or log records (they carry the actor ref), your event listeners,
  outboxes, read models and backups. Apply your own retention or erasure to them.

## Export (Art. 15 / 20)

`SplitQueries::exportMemberData(MemberRef)` returns, for every ledger of the member, a `MemberLedgerExport`: the ledger
(ref, currency), the member's balance and label, every expense revision it paid or shares in (with its texts) and every
settlement it is a party of. Serialise it into your DSAR file.

**What the export does not include** (add it from your side when the request needs it):

- facts where the person only **acted** (created, corrected, recorded or voided something as an actor) without being
  the payer, a participant or a party, and actions in ledgers where they are not a member;
- the idempotency records (keys and request hashes only, no content) and the audit trail (AuditKit's own export);
- ledgers where the member was already erased (its ref is a pseudonym and no longer matches);
- free text by others that names the person.

## Purge of a ledger

`SplitOperations::purgeLedger(LedgerRef)` / `nowo:split-kit:ledger:purge` deletes every row of the ledger in chunks
(the ledger is marked `purging` first, so it disappears for readers at once). Use it for your retention rule (for
example: a plan purged 30 days after it ended).

## Free text

Free text written by a member stays after its erasure, because it belongs to the shared record. When a text itself is
personal data (a name in a label), `redactText(LedgerRef, ExpenseId|SettlementId)` (managers or host code) blanks the
label / note and the reasons of every revision of that fact, audited.

## Errors, logs, events and audit

Never a label, note or reason: exception messages are static, log context holds ids and counts, events carry value
objects and ids, audit records carry operation, ledger, subject id, revision, amount, actor and channel.

## Retention

| Data | Kept until |
| --- | --- |
| Ledgers and facts | You purge the ledger |
| Idempotency records | The ledger is purged (default, Q-SPL-7) or `idempotency.ttl` (≥ 30 days) with `idempotency:purge` / the Scheduler bridge |
| Audit (AuditKit) | AuditKit's own retention |

## Host checklist

- List SplitKit's tables in your record of processing activities.
- Call `eraseMember()` from your account-deletion flow and `purgeLedger()` from your retention job.
- Include `exportMemberData()` in your DSAR export.
- Show "Former member" for erased members (`label` is `null`, `status` is `erased`).
