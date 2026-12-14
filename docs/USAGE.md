# Usage

## Table of contents

- [Concepts](#concepts)
- [Contexts: who is calling](#contexts-who-is-calling)
- [Standard Symfony host](#standard-symfony-host)
- [DDD / hexagonal host](#ddd--hexagonal-host)
- [Operations](#operations)
  - [Ledgers and members](#ledgers-and-members)
  - [Expenses](#expenses)
  - [Settlements](#settlements)
  - [Queries](#queries)
  - [Amounts from user input](#amounts-from-user-input)
- [Idempotency](#idempotency)
- [Errors](#errors)
- [Events](#events)
- [Access mapping](#access-mapping)
- [Contract test kit](#contract-test-kit)
- [Console](#console)

## Concepts

| Concept | Value object | Notes |
| --- | --- | --- |
| Ledger | `LedgerRef` (your id: a trip, a plan, a group) | One currency (`CurrencyCode`) and exponent (`MinorUnits`, 0..3) |
| Member | `MemberRef` (your account / membership id) | Optional display label; `Active`, `Left` or `Erased` |
| Actor | `ActorRef` (who acts: a user identifier, `system`, a job) | Recorded on every fact and in the audit |
| Expense | `ExpenseId` (UUID v7) | Payer, total in minor units, split mode, participants; revisions |
| Settlement | `SettlementId` (UUID v7) | A payment from one member to another; voidable |
| Amount | `int` minor units | Never a float; `100,01 EUR` is `10001` |

Refs are compared **exactly** (no trimming, no case folding, no Unicode normalisation): `Bob`, `bob` and `bob ` are
three different members (REQ-SEC-006). Use canonical lowercase UUIDs or your entity ids.

## Contexts: who is calling

Every operation takes a `SplitContext` (the last argument):

| Context | Use | Access |
| --- | --- | --- |
| `SplitContext::http(?ActorRef)` | A web request of a signed-in user (default when omitted: the current security user) | The checker decides (`can()` with the security user) |
| `SplitContext::host(ActorRef)` | Your own Application code (a use case, a listener, a job) | Managing ledgers and members is granted; the rest goes through `canForActor()` |
| `SplitContext::console(?ActorRef)` | Console commands | Granted (the operator is trusted) |

On the HTTP channel the security user is bound to its actor: by default the user identifier is the actor ref. When your
identifiers are not your member refs (e-mail sign-in, member refs that are your own ids), give `actor_resolver` a
service that implements `SplitUserActorResolverInterface`: `current()` for the current token and `actorFor($user)` for
a given user, with the same answer. The guard, the voter and the default checker then bind a user to `actorFor($user)`,
so the HTTP channel works without falling back to `SplitContext::host()`:

```php
final readonly class AccountActorResolver implements SplitUserActorResolverInterface
{
    public function __construct(private Security $security, private AccountDirectory $accounts) {}

    public function current(): ?ActorRef
    {
        $user = $this->security->getUser();

        return $user === null ? null : $this->actorFor($user);
    }

    public function actorFor(object $user): ?ActorRef
    {
        $id = $user instanceof UserInterface ? $this->accounts->idOf($user->getUserIdentifier()) : null;

        return $id === null ? null : new ActorRef($id);
    }
}
```

```yaml
nowo_split_kit:
    actor_resolver: App\Split\AccountActorResolver
```

## Standard Symfony host

```php
#[Route('/trips/{id}/expenses', methods: ['POST'])]
public function add(Trip $trip, Request $request, SplitOperations $ops): Response
{
    $this->denyAccessUnlessGranted('SPLIT_EXPENSE_CREATE', new SplitPermissionSubject(new LedgerRef((string) $trip->getId())));
    // ... CSRF-checked form with payer, amount, participants
    $result = $ops->createExpense(new LedgerRef((string) $trip->getId()), $input);   // http context, current user
    return $this->redirectToRoute('trip_show', ['id' => $trip->getId()]);
}
```

- Mapping: `attribute` on the default connection.
- Access: the default checker (members, creators, payers, parties) plus `security.manager_roles`.
- Actor: the security user's identifier (`SecurityActorResolver`); member refs are the same identifiers.
- Keep a member list in sync: call `ensureMember()` when someone joins the group and `leaveMember()` when they go.

## DDD / hexagonal host

Your domain does not see the bundle. Your Application layer implements its own port with SplitKit:

```php
final class SplitKitPlanLedger implements PlanLedgerPort   // in your Infrastructure layer
{
    public function __construct(private SplitOperations $ops, private SplitQueries $queries) {}

    public function open(PlanId $plan): void
    {
        $this->ops->ensureLedger(new LedgerRef($plan->toString()), new CurrencyCode('EUR'), new MinorUnits(2), SplitContext::host(new ActorRef('system')));
    }

    public function addExpense(PlanId $plan, AccountId $by, NewExpense $e): string
    {
        return $this->ops->createExpense(new LedgerRef($plan->toString()), $this->map($e), null, SplitContext::host(new ActorRef($by->toString())))->id;
    }
}
```

- Mapping: `doctrine.mapping: xml`, the same or a separate connection.
- Access: an own `SplitKitAccessCheckerInterface` over your membership model (`security.access_checker`), checked with
  the shipped [contract test kit](#contract-test-kit); an own `SplitActorResolverInterface` (`actor_resolver`).
- Events: a listener maps the bundle events (ids only) to your outbox or bus.
- `ManageMembers` / `ManageLedger` are your use cases: call them with `SplitContext::host()`.

## Operations

`SplitOperations` writes, `SplitQueries` reads, `LedgerMaintenance` verifies and purges. All are services (public,
autowirable), stateless and safe in worker mode.

### Ledgers and members

| Method | Notes |
| --- | --- |
| `ensureLedger(ref, currency, minorUnits)` | Idempotent; the currency cannot change once there are facts (`SPLIT_010`) |
| `changeLedgerCurrency(ref, currency, minorUnits)` | Only while the ledger is empty |
| `lockLedger(ref)` / `unlockLedger(ref)` | A locked ledger refuses every write (`SPLIT_009`) |
| `ensureMember(ref, memberRef, label)` | Idempotent; re-activates a member that left; `SPLIT_015` above `max_members_per_ledger` |
| `renameMember(ref, memberRef, label)` | Label only (display) |
| `leaveMember(ref, memberRef)` | Needs a zero balance by default (`SPLIT_011`) |

### Expenses

```php
new ExpenseInput(
    payer: new MemberRef('alice'),
    totalMinor: 9000,
    mode: SplitMode::Shares,                       // Equal | Exact | Percentage | Shares
    participants: [
        new ParticipantInput(new MemberRef('alice'), 2),   // value: amount (Exact), basis points (Percentage), weight (Shares), null (Equal)
        new ParticipantInput(new MemberRef('bob'), 1),
    ],
    label: 'Dinner',
    occurredOn: '2026-12-01',
    externalRef: 'receipt-123',
);
```

| Method | Notes |
| --- | --- |
| `createExpense(ref, input, ?key)` | Returns `OperationResult(id, revision, replayed)` |
| `correctExpense(ref, id, expectedRevision, input, ?reason, ?key)` | A new revision; `SPLIT_005` when `expectedRevision` is stale. After a settlement: `SPLIT_EXPENSE_CORRECT_SETTLED` and a reason |
| `voidExpense(ref, id, expectedRevision, ?reason, ?key)` | Removes the expense from the balances; history kept |

The split rules (equal, exact, basis points, shares, largest remainder, ties by member id) are in
[ALGORITHMS.md](ALGORITHMS.md).

### Settlements

| Method | Notes |
| --- | --- |
| `recordSettlement(ref, SettlementInput(from, to, amountMinor, ?note), key)` | Key required by default (`SPLIT_017`); capped at what `from` owes and `to` is owed (`SPLIT_007` with `pendingMinor`) |
| `voidSettlement(ref, id, ?reason, ?key)` | The recorder within `settlement.void_window`, or a manager |

### Queries

| Method | Returns |
| --- | --- |
| `ledger(ref)` | `LedgerView` (currency, exponent, status, revision) |
| `balances(ref)` | `BalanceView`: `balances` (`MemberBalance` per member, sorted by ref byte order) and `suggested` (`TransferPlan`: `algorithm`, `minimal`, `transfers`) |
| `expenses(ref, ?after, limit)` / `settlements(ref, ?after, limit)` | `Page` (keyset by `created_at`, `id`; 50 per page) |
| `expense(ref, id)` / `history(ref, id)` | `ExpenseView` / `ExpenseHistory` (every revision with its shares) |
| `settlement(ref, id)` | `SettlementView` (`SPLIT_016` when it is not in this ledger) |
| `exportMemberData(memberRef)` | Art. 15 / 20 export, see [PRIVACY.md](PRIVACY.md) |

The ledger `revision` grows on every write: use it as an ETag.

`ExpenseView` tells a form what a correction or a void will need before it is sent: `ledgerRevision` (the ledger
revision the expense was created at), `hasLaterSettlement` (a still-recorded settlement came after it: the action is
`SPLIT_EXPENSE_CORRECT_SETTLED`) and `reasonRequired` (`hasLaterSettlement` while
`audit.require_reason_after_settlement`). They are read without a lock; the write unit checks again.
`SettlementView::$ledgerRevision` is the revision the settlement was recorded at.

### Amounts from user input

`MinorAmountParser::parse('100,01', new MinorUnits(2), DecimalStyle::Comma)` gives `10001` with integer arithmetic only;
`1.000,00`, `100,015`, `-1` and `1e3` are refused. `MinorAmountFormatter::format(10001, new MinorUnits(2),
DecimalStyle::Comma)` gives `100,01`.

## Idempotency

Pass an `IdempotencyKey` (1..255 visible ASCII characters, generated by your form or the client's `Idempotency-Key`
header) to any write. The bundle stores (ledger, actor, operation, key, request hash, result) in the same transaction
as the write:

- the same key and the same request again returns the **original** result with `replayed: true`, even after the
  pending amount reached zero;
- the same key with a different request is refused (`SPLIT_008`);
- rows live as long as the ledger (`idempotency.ttl: null`) or the configured TTL (≥ 30 days).

## Errors

Every refusal is a `SplitKitException` with a stable `errorCode()`, a translation key (`errorKey()`, domain
`NowoSplitKitBundle`) and `parameters()` (amounts, rule and field names; never a label, note or ref):

| Code | Exception | When |
| --- | --- | --- |
| `SPLIT_001` | `LedgerNotFoundException` | No such ledger, or not visible to the actor |
| `SPLIT_002` | `UnknownMemberException` | A member is not in the ledger or not active |
| `SPLIT_003` | `InvalidSplitException` | Split rule broken (`rule`: no participants, duplicate, sum mismatch, ...) |
| `SPLIT_004` | `AmountOutOfRangeException` | Amount ≤ 0 or above `max_amount_minor` |
| `SPLIT_005` | `StaleRevisionException` | `expectedRevision` is not the current one |
| `SPLIT_006` | `AlreadyVoidedException` | Voiding twice |
| `SPLIT_007` | `SettlementExceedsPendingException` | Settlement above the pending amount of the pair |
| `SPLIT_008` | `IdempotencyKeyReusedException` | Key reused with another request |
| `SPLIT_009` | `LedgerLockedException` | Ledger locked |
| `SPLIT_010` | `CurrencyChangeRefusedException` | Currency change on a ledger with facts |
| `SPLIT_011` | `MemberHasBalanceException` | Leaving with a balance |
| `SPLIT_012` | `SamePartyException` | Settlement from a member to itself |
| `SPLIT_013` | `LedgerInvariantBrokenException` | Σ balances ≠ 0 (never expected; run `verify`) |
| `SPLIT_014` | `InvalidValueException` | A value is malformed (`field`) |
| `SPLIT_015` | `LedgerFullException` | `max_members_per_ledger` reached |
| `SPLIT_016` | `FactNotFoundException` | No such expense / settlement in this ledger |
| `SPLIT_017` | `IdempotencyKeyRequiredException` | Key missing for an operation in `idempotency.required_for` |
| `ACCESS_001` | `AccessDeniedException` (`hidden`) | The ledger is not visible to the actor (shown as "not found") |
| `ACCESS_002` | `AccessDeniedException` | The ledger is visible but the action is denied |

Lock contention after the last replay surfaces as transaction-contract's `ConcurrencyConflict` (`CONFLICT_001`: nothing
written; `CONFLICT_002`: a resumable run was partly done). See [CONCURRENCY.md](CONCURRENCY.md).

## Events

Dispatched **after the commit** on the Symfony event dispatcher, carrying value objects and ids only (never a label
or note): `LedgerCreatedEvent`, `MemberAddedEvent`, `MemberLeftEvent`, `MemberErasedEvent`, `ExpenseRecordedEvent`,
`ExpenseCorrectedEvent`, `ExpenseVoidedEvent`, `SettlementRecordedEvent`, `SettlementVoidedEvent` and
`LedgerBalancesChangedEvent` (all extend `SplitLedgerEvent`: ledger, ledger revision, actor, channel, time). A
replayed call dispatches nothing.

Inside a host transaction the events wait for its commit and may run during a later call (the bundle's next write, or
the end of the request, command or message): a listener takes the actor and channel **from the event**, never from the
current security token or a "current actor" service ([CONCURRENCY.md](CONCURRENCY.md#host-options)).

## Access mapping

| Voter attribute (`SplitAction`) | Default rule |
| --- | --- |
| `SPLIT_VIEW`, `SPLIT_EXPENSE_CREATE` | an active member, or a manager |
| `SPLIT_EXPENSE_CORRECT`, `SPLIT_EXPENSE_VOID` | the creator or the payer, or a manager |
| `SPLIT_EXPENSE_CORRECT_SETTLED` | a manager |
| `SPLIT_SETTLEMENT_RECORD` | a party: `from` or `to` (Q-SPL-6) |
| `SPLIT_SETTLEMENT_VOID` | the recorder within the void window, or a manager |
| `SPLIT_MEMBERS_MANAGE`, `SPLIT_LEDGER_MANAGE` | a manager; `host` and `console` contexts are granted |

Every operation checks access **inside** its write unit, after locking the ledger, against fresh data. A listener on
`nowo_split_kit.access_check` (`SplitAccessCheckEvent`) can deny (a deny sticks) or grant. Non-members get
`ACCESS_001`, worded like a missing ledger (the ledger is not revealed). Details in [SECURITY.md](SECURITY.md).

## Contract test kit

```php
final class PlanMembershipCheckerTest extends SplitKitAccessCheckerContractTestCase
{
    protected function createChecker(): SplitKitAccessCheckerInterface { return new PlanMembershipChecker(/* ... */); }
    protected function createPlainUser(string $identifier): object { return new User($identifier); }
}
```

It proves: everything denied without a user, a stranger denied, settled corrections for managers only, settlements
only by a party, and, as a baseline, that a member may view the ledger. The baseline fails when your checker refuses
the kit's refs for their shape (it would otherwise pass every denial without testing anything): the refs default to
short names (`contract-ledger`, `alice`, `bob`, `carol`, `mallory`); override them with refs of your shape.
`createPlainUser()` receives the actor ref of a member (`memberRef(...)->value`): with an identifier mapping
(`SplitUserActorResolverInterface`), return a user whose `actorFor()` is that ref.

```php
protected function ledgerRef(): LedgerRef { return new LedgerRef('0193b0a1-0000-7000-8000-0000000001ed'); }

protected function memberRef(string $role): MemberRef
{
    return new MemberRef(self::MEMBER_IDS[$role]);   // one UUID per role: alice, bob, carol, mallory
}
```

## Console

| Command | Purpose | Exit codes |
| --- | --- | --- |
| `nowo:split-kit:ledger:show <ledgerRef> [--format=table\|json]` | Balances and suggested transfers | 0, 2 |
| `nowo:split-kit:verify [ledgerRef] [--repair --actor=]` | Recompute balances from the facts; repair drift (audited) | 0, 1, 8 drift found |
| `nowo:split-kit:member:erase <memberRef> --yes --actor=` | Erasure in every ledger ([PRIVACY.md](PRIVACY.md)) | 0, 1, 6 partial (resumable) |
| `nowo:split-kit:ledger:purge <ledgerRef> --yes --actor=` | Chunked delete of a ledger | 0, 1, 6 partial |
| `nowo:split-kit:idempotency:purge` | Delete records older than `idempotency.ttl` | 0, 1, 5 conflict |
