# Code inventory — 100% traceability

**Baseline spec**: [`spec.md`](spec.md)
**Package**: `nowo-tech/split-kit-bundle`
**Last audited**: 2026-12-14 (0.1.0 with the QSA fold, branch `feat/0.1.0`)

Scope: every file under `src/` (PHP classes, interfaces and enums, the Doctrine XML mappings, the translation
catalogues; `src/Testing` ships with the package and counts as production). Audit command: `find src -type f | wc -l`
→ **174**. Requirement IDs are defined in [`spec.md`](spec.md#functional-requirements).

| Source file | Spec section | Requirement IDs |
| --- | --- | --- |
| `src/Application/Input/ExpenseInput.php` | Operations | FR-EXPENSE-001, FR-SETTLE-001 |
| `src/Application/Input/ParticipantInput.php` | Operations | FR-EXPENSE-001, FR-SETTLE-001 |
| `src/Application/Input/SettlementInput.php` | Operations | FR-EXPENSE-001, FR-SETTLE-001 |
| `src/Application/Internal/Access.php` | Access | FR-ACCESS-001 |
| `src/Application/Internal/Idempotency.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Application/Internal/LedgerUnit.php` | Concurrency and idempotency | FR-CONC-001, FR-BAL-001 |
| `src/Application/Internal/UnitWork.php` | Concurrency and idempotency | FR-CONC-001 |
| `src/Application/Internal/Views.php` | Operations | FR-QUERY-001 |
| `src/Application/LedgerMaintenance.php` | Storage | FR-STORAGE-002 |
| `src/Application/SplitContext.php` | Access | FR-ACCESS-001 |
| `src/Application/SplitOperations.php` | Operations | FR-LEDGER-001, FR-MEMBER-001, FR-EXPENSE-001, FR-EXPENSE-002, FR-SETTLE-001, FR-GDPR-001, FR-CONC-001 |
| `src/Application/SplitQueries.php` | Operations | FR-QUERY-001, FR-GDPR-001 |
| `src/Application/View/BalanceView.php` | Operations | FR-QUERY-001 |
| `src/Application/View/ExpenseHistory.php` | Operations | FR-QUERY-001 |
| `src/Application/View/ExpenseView.php` | Operations | FR-QUERY-001 |
| `src/Application/View/LedgerView.php` | Operations | FR-QUERY-001 |
| `src/Application/View/MemberBalance.php` | Operations | FR-QUERY-001 |
| `src/Application/View/MemberLedgerExport.php` | Privacy | FR-GDPR-001 |
| `src/Application/View/OperationResult.php` | Operations | FR-QUERY-001 |
| `src/Application/View/Page.php` | Operations | FR-QUERY-001 |
| `src/Application/View/RevisionView.php` | Operations | FR-QUERY-001 |
| `src/Application/View/RunReport.php` | Privacy | FR-GDPR-001 |
| `src/Application/View/SettlementView.php` | Operations | FR-QUERY-001 |
| `src/Application/View/ShareView.php` | Operations | FR-QUERY-001 |
| `src/Application/View/VerifyReport.php` | Storage | FR-STORAGE-002 |
| `src/Bridge/AuditKit/AuditKitSplitAuditSink.php` | Audit and events | FR-AUDIT-001, FR-BUNDLE-003 |
| `src/Bridge/CurrencyKit/CurrencyKitExponentProvider.php` | Bundle and DI | FR-BUNDLE-003, FR-MONEY-001 |
| `src/Bridge/Scheduler/PurgeSplitIdempotency.php` | Storage | FR-STORAGE-002, FR-BUNDLE-003 |
| `src/Bridge/Scheduler/PurgeSplitIdempotencyHandler.php` | Storage | FR-STORAGE-002, FR-BUNDLE-003 |
| `src/Bridge/Scheduler/SplitKitPurgeSchedule.php` | Storage | FR-STORAGE-002, FR-BUNDLE-003 |
| `src/Domain/Access/SplitSubject.php` | Access | FR-ACCESS-001 |
| `src/Domain/Audit/SplitAuditRecord.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Balance/BalanceSheet.php` | Split, balances, transfers | FR-BAL-001 |
| `src/Domain/Balance/MemberNet.php` | Split, balances, transfers | FR-BAL-001 |
| `src/Domain/Balance/Transfer.php` | Split, balances, transfers | FR-TRANSFER-001 |
| `src/Domain/Balance/TransferPlan.php` | Split, balances, transfers | FR-TRANSFER-001 |
| `src/Domain/Balance/TransferPlanner.php` | Split, balances, transfers | FR-TRANSFER-001 |
| `src/Domain/Config/SplitKitSettings.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Event/ExpenseCorrectedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/ExpenseRecordedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/ExpenseVoidedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/LedgerBalancesChangedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/LedgerCreatedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/MemberAddedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/MemberErasedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/MemberLeftEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/SettlementRecordedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/SettlementVoidedEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Event/SplitLedgerEvent.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Exception/AccessDeniedException.php` | Access | FR-ACCESS-001 |
| `src/Domain/Exception/AlreadyVoidedException.php` | Operations | FR-EXPENSE-001, FR-SETTLE-001 |
| `src/Domain/Exception/AmountOutOfRangeException.php` | Identifiers and money | FR-MONEY-001 |
| `src/Domain/Exception/CurrencyChangeRefusedException.php` | Operations | FR-LEDGER-001 |
| `src/Domain/Exception/FactNotFoundException.php` | Operations | FR-EXPENSE-001, FR-SETTLE-001 |
| `src/Domain/Exception/IdempotencyKeyRequiredException.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Domain/Exception/IdempotencyKeyReusedException.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Domain/Exception/InvalidSplitException.php` | Split, balances, transfers | FR-SPLIT-001 |
| `src/Domain/Exception/InvalidValueException.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Exception/LedgerFullException.php` | Operations | FR-MEMBER-001 |
| `src/Domain/Exception/LedgerInvariantBrokenException.php` | Split, balances, transfers | FR-BAL-001 |
| `src/Domain/Exception/LedgerLockedException.php` | Operations | FR-LEDGER-001 |
| `src/Domain/Exception/LedgerNotFoundException.php` | Operations | FR-LEDGER-001 |
| `src/Domain/Exception/MemberHasBalanceException.php` | Operations | FR-MEMBER-001 |
| `src/Domain/Exception/SamePartyException.php` | Operations | FR-SETTLE-001 |
| `src/Domain/Exception/SettlementExceedsPendingException.php` | Operations | FR-SETTLE-001 |
| `src/Domain/Exception/SplitKitException.php` | Operations | FR-I18N-001 |
| `src/Domain/Exception/StaleRevisionException.php` | Operations | FR-EXPENSE-001 |
| `src/Domain/Exception/UnknownMemberException.php` | Operations | FR-MEMBER-001 |
| `src/Domain/Ledger/BalanceFacts.php` | Split, balances, transfers | FR-BAL-001, FR-SETTLE-001 |
| `src/Domain/Ledger/Expense.php` | Operations | FR-LEDGER-001, FR-MEMBER-001, FR-EXPENSE-001 |
| `src/Domain/Ledger/ExpenseRevision.php` | Operations | FR-LEDGER-001, FR-MEMBER-001, FR-EXPENSE-001 |
| `src/Domain/Ledger/IdempotencyRecord.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Domain/Ledger/Ledger.php` | Operations | FR-LEDGER-001, FR-MEMBER-001, FR-EXPENSE-001 |
| `src/Domain/Ledger/Member.php` | Operations | FR-LEDGER-001, FR-MEMBER-001, FR-EXPENSE-001 |
| `src/Domain/Ledger/Settlement.php` | Operations | FR-SETTLE-001 |
| `src/Domain/Ledger/ShareLine.php` | Operations | FR-LEDGER-001, FR-MEMBER-001, FR-EXPENSE-001 |
| `src/Domain/Model/ActorRef.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/Channel.php` | Access | FR-ACCESS-001 |
| `src/Domain/Model/CurrencyCode.php` | Identifiers and money | FR-MONEY-001 |
| `src/Domain/Model/DecimalStyle.php` | Identifiers and money | FR-MONEY-001 |
| `src/Domain/Model/ExactText.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/ExpenseId.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/ExpenseStatus.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/IdempotencyKey.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Domain/Model/LedgerId.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/LedgerRef.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/LedgerStatus.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/MemberId.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/MemberRef.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/MemberStatus.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/MinorUnits.php` | Identifiers and money | FR-MONEY-001 |
| `src/Domain/Model/OperationName.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Domain/Model/Revision.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/SettlementId.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/SettlementStatus.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Model/SplitAction.php` | Access | FR-ACCESS-001 |
| `src/Domain/Model/SplitMode.php` | Split, balances, transfers | FR-SPLIT-001 |
| `src/Domain/Model/UuidText.php` | Identifiers and money | FR-ID-001 |
| `src/Domain/Money/MinorAmountFormatter.php` | Identifiers and money | FR-MONEY-001 |
| `src/Domain/Money/MinorAmountParser.php` | Identifiers and money | FR-MONEY-001 |
| `src/Domain/Port/CurrencyExponentProviderInterface.php` | Bundle and DI | FR-MONEY-001, FR-BUNDLE-003 |
| `src/Domain/Port/IdGeneratorInterface.php` | Storage | FR-STORAGE-001 |
| `src/Domain/Port/LedgerStoreInterface.php` | Storage | FR-STORAGE-001, FR-CONC-001 |
| `src/Domain/Port/SplitAccessGateInterface.php` | Access | FR-ACCESS-001 |
| `src/Domain/Port/SplitActorResolverInterface.php` | Access | FR-ACCESS-001 |
| `src/Domain/Port/SplitAuditSinkInterface.php` | Audit and events | FR-AUDIT-001 |
| `src/Domain/Port/SplitKitAccessCheckerInterface.php` | Access | FR-ACCESS-001 |
| `src/Domain/Port/SplitKitConfigProviderInterface.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Port/SplitUserActorResolverInterface.php` | Access | FR-ACCESS-001, FR-ACCESS-002 (0.1.1) |
| `src/Domain/Port/WriteRunnerInterface.php` | Concurrency and idempotency | FR-CONC-001 |
| `src/Domain/Split/SplitPart.php` | Split, balances, transfers | FR-SPLIT-001 |
| `src/Domain/Split/SplitShare.php` | Split, balances, transfers | FR-SPLIT-001 |
| `src/Domain/Split/Splitter.php` | Split, balances, transfers | FR-SPLIT-001 |
| `src/Domain/Support/CanonicalJson.php` | Concurrency and idempotency | FR-IDEM-001 |
| `src/Infrastructure/Dbal/AfterCommit/AfterCommitBoundaryListener.php` | Audit and events | FR-AUDIT-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/AfterCommit/AfterCommitConnection.php` | Audit and events | FR-AUDIT-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/AfterCommit/AfterCommitMiddleware.php` | Audit and events | FR-AUDIT-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/AfterCommit/AfterCommitQueue.php` | Audit and events | FR-AUDIT-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/ConnectionOnlyRegistry.php` | Concurrency and idempotency | FR-CONC-001 |
| `src/Infrastructure/Dbal/DbalLedgerStore.php` | Storage | FR-STORAGE-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/DbalSql.php` | Storage | FR-STORAGE-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/DbalWriteRunner.php` | Concurrency and idempotency | FR-CONC-001 |
| `src/Infrastructure/Dbal/Row.php` | Storage | FR-STORAGE-001, FR-CONC-001 |
| `src/Infrastructure/Dbal/TableNames.php` | Storage | FR-STORAGE-001, FR-CONC-001 |
| `src/Infrastructure/Doctrine/Entity/SplitExpense.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/SplitExpenseRevision.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/SplitExpenseShare.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/SplitIdempotency.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/SplitLedger.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/SplitMember.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/SplitSettlement.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/SchemaMetadataListener.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Support/PsrLogAuditSink.php` | Audit and events | FR-AUDIT-001 |
| `src/Infrastructure/Support/StaticConfigProvider.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Infrastructure/Support/UuidV7IdGenerator.php` | Storage | FR-STORAGE-001 |
| `src/Infrastructure/Symfony/Command/CommandSupport.php` | Console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/IdempotencyPurgeCommand.php` | Console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/LedgerPurgeCommand.php` | Console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/LedgerShowCommand.php` | Console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/MemberEraseCommand.php` | Console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/VerifyCommand.php` | Console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/BridgePass.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-003 |
| `src/Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-003 |
| `src/Infrastructure/Symfony/DependencyInjection/Requirement.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-003 |
| `src/Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-003 |
| `src/Infrastructure/Symfony/Event/SplitAccessCheckEvent.php` | Access | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Event/SplitKitEvents.php` | Access | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/ConfigurableSplitKitAccessChecker.php` | Access | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/SecurityActorResolver.php` | Access | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/SplitKitGuard.php` | Access | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/SplitKitVoter.php` | Access | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/SplitPermissionSubject.php` | Access | FR-ACCESS-001 |
| `src/NowoSplitKitBundle.php` | Bundle and DI | FR-BUNDLE-001, FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitExpense.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitExpenseRevision.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitExpenseShare.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitIdempotency.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitLedger.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitMember.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/SplitSettlement.orm.xml` | Storage | FR-STORAGE-001 |
| `src/Resources/translations/NowoSplitKitBundle.ca.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.de.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.en.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.es.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.eu.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.fr.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.gl.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.it.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.nl.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoSplitKitBundle.pt.yaml` | Translations | FR-I18N-001 |
| `src/Testing/SplitKitAccessCheckerContractTestCase.php` | Access | FR-ACCESS-002 |
| `src/Testing/Support/GrantAllGate.php` | Access | FR-ACCESS-002 |
| `src/Testing/Support/InMemoryLedgerStore.php` | Access | FR-ACCESS-002 |
| `src/Testing/Support/InMemoryWriteRunner.php` | Access | FR-ACCESS-002 |
| `src/Testing/Support/SequentialIdGenerator.php` | Access | FR-ACCESS-002 |
