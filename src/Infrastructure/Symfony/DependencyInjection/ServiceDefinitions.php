<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\SplitKitBundle\Application\LedgerMaintenance;
use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Bridge\AuditKit\AuditKitSplitAuditSink;
use Nowo\SplitKitBundle\Bridge\CurrencyKit\CurrencyKitExponentProvider;
use Nowo\SplitKitBundle\Bridge\Scheduler\PurgeSplitIdempotency;
use Nowo\SplitKitBundle\Bridge\Scheduler\PurgeSplitIdempotencyHandler;
use Nowo\SplitKitBundle\Bridge\Scheduler\SplitKitPurgeSchedule;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitBoundaryListener;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitMiddleware;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalLedgerStore;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\SplitKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\SplitKitBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\SplitKitBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\SplitKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\IdempotencyPurgeCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\LedgerPurgeCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\LedgerShowCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\MemberEraseCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\VerifyCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\BridgePass;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\ConfigurableSplitKitAccessChecker;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitKitGuard;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitKitVoter;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

use function sprintf;

/**
 * Registers the bundle's services from the processed configuration (contract section 16). Optional collaborators
 * (logger, event dispatcher, token storage, translator, AuditKit, CurrencyKit, Scheduler, Security) are wired only when
 * present ({@see BridgePass} for the bridges).
 */
final class ServiceDefinitions
{
    /** Service and parameter prefix. */
    public const P = 'nowo_split_kit.';

    /** Console commands. */
    private const COMMANDS = [
        LedgerShowCommand::class       => SplitQueries::class,
        VerifyCommand::class           => LedgerMaintenance::class,
        MemberEraseCommand::class      => SplitOperations::class,
        LedgerPurgeCommand::class      => SplitOperations::class,
        IdempotencyPurgeCommand::class => LedgerMaintenance::class,
    ];

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException when an enabled bridge misses its package
     */
    public static function register(ContainerBuilder $container, array $config): void
    {
        /** @var array{doctrine: array{connection: string, entity_manager: ?string, table_prefix: string, mapping: string}, transaction: array{max_replays: int}, limits: array{max_amount_minor: int, max_participants: int, max_members_per_ledger: int}, transfers: array{exact_max_members: int}, settlement: array{cap: string, void_window: string}, members: array{leave_requires_zero: bool}, idempotency: array{required_for: list<string>, ttl: ?string}, audit: array{auditkit: bool, sink: ?string, require_reason_after_settlement: bool}, security: array{manager_roles: list<string>, access_checker: ?string, allow_unauthenticated: bool}, actor_resolver: ?string, config_provider: ?string, scheduler: array{enabled: bool, frequency: string}} $config */
        $p      = self::P;
        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $events = new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $clock  = new Reference('clock');
        $tokens = new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE);

        $container->setDefinition(SplitKitSettings::class, new Definition(SplitKitSettings::class, [
            $config['limits']['max_amount_minor'],
            $config['limits']['max_participants'],
            $config['limits']['max_members_per_ledger'],
            $config['transfers']['exact_max_members'],
            ConfigurationTree::seconds($config['settlement']['void_window']) ?? 86_400,
            $config['idempotency']['ttl'] === null ? null : ConfigurationTree::seconds($config['idempotency']['ttl']),
            array_map(static fn (string $operation): OperationName => OperationName::from($operation), $config['idempotency']['required_for']),
            $config['members']['leave_requires_zero'],
            $config['audit']['require_reason_after_settlement'],
        ]));
        $container->setDefinition(StaticConfigProvider::class, new Definition(StaticConfigProvider::class, [new Reference(SplitKitSettings::class)]));
        $container->setAlias(SplitKitConfigProviderInterface::class, $config['config_provider'] ?? StaticConfigProvider::class);
        $container->setDefinition(UuidV7IdGenerator::class, new Definition(UuidV7IdGenerator::class));
        $container->setAlias(IdGeneratorInterface::class, UuidV7IdGenerator::class);

        // Storage: DBAL on the configured connection, one write unit per operation (no entity manager touched).
        $container->setAlias($p . 'connection', sprintf('doctrine.dbal.%s_connection', $config['doctrine']['connection']));
        $container->setDefinition(TableNames::class, new Definition(TableNames::class, [$config['doctrine']['table_prefix']]));
        $container->setDefinition(DbalLedgerStore::class, new Definition(DbalLedgerStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class)]));
        $container->setAlias(LedgerStoreInterface::class, DbalLedgerStore::class);
        $container->setDefinition($p . 'write_unit', (new Definition(WriteUnit::class, [
            new Definition(ConnectionOnlyRegistry::class, [new Reference($p . 'connection')]),
            new Definition(WriteUnitPolicy::class, [$config['transaction']['max_replays']]),
            null,
            $clock,
            $logger,
            null,
            new Reference('nowo_transaction_doctrine.commit_ledger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'split_kit']));
        // Events and audit after the host's outermost commit when a unit joins a host transaction (REQ-ARCH-001 rule 7).
        $container->setDefinition(AfterCommitQueue::class, (new Definition(AfterCommitQueue::class, [$logger]))
            ->addTag('kernel.reset', ['method' => 'reset'])
            ->addTag('monolog.logger', ['channel' => 'split_kit']));
        $boundary = (new Definition(AfterCommitBoundaryListener::class, [new Reference(AfterCommitQueue::class)]))
            ->addTag('kernel.event_listener', ['event' => 'kernel.finish_request', 'method' => 'onFinishRequest', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'onBoundary', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'onBoundary', 'priority' => -1024]);
        foreach (['Symfony\Component\Messenger\Event\WorkerMessageHandledEvent', 'Symfony\Component\Messenger\Event\WorkerMessageFailedEvent'] as $event) {
            $boundary->addTag('kernel.event_listener', ['event' => $event, 'method' => 'onBoundary', 'priority' => -1024]);
        }
        $container->setDefinition(AfterCommitBoundaryListener::class, $boundary);
        $container->setDefinition(AfterCommitMiddleware::class, (new Definition(AfterCommitMiddleware::class, [new Reference(AfterCommitQueue::class)]))
            ->addTag('doctrine.middleware', ['connection' => $config['doctrine']['connection']]));
        $container->setDefinition(DbalWriteRunner::class, new Definition(DbalWriteRunner::class, [
            new Reference($p . 'write_unit'),
            (new Definition(DoctrineTransactionRunner::class))->setFactory([DoctrineTransactionRunner::class, 'forConnection'])->setArguments([new Reference($p . 'connection'), 1, $logger]),
            new Reference($p . 'connection'),
            new Reference(AfterCommitQueue::class),
        ]));
        $container->setAlias(WriteRunnerInterface::class, DbalWriteRunner::class);
        $container->setDefinition(SchemaMetadataListener::class, (new Definition(SchemaMetadataListener::class, [$config['doctrine']['table_prefix']]))
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']));

        // Access: checker, guard, voter, actor resolver.
        $container->setDefinition(ConfigurableSplitKitAccessChecker::class, new Definition(ConfigurableSplitKitAccessChecker::class, [
            $config['security']['manager_roles'],
            new Reference('security.role_hierarchy', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(SplitActorResolverInterface::class),
        ]));
        $container->setAlias(SplitKitAccessCheckerInterface::class, $config['security']['access_checker'] ?? ConfigurableSplitKitAccessChecker::class);
        $container->setDefinition(SplitKitGuard::class, new Definition(SplitKitGuard::class, [
            new Reference(SplitKitAccessCheckerInterface::class),
            new Reference('event_dispatcher'),
            $config['security']['allow_unauthenticated'],
            $tokens,
            new Reference(SplitActorResolverInterface::class),
        ]));
        $container->setAlias(SplitAccessGateInterface::class, SplitKitGuard::class);
        if (class_exists(Voter::class)) {
            $container->setDefinition(SplitKitVoter::class, (new Definition(SplitKitVoter::class, [new Reference(SplitAccessGateInterface::class)]))->addTag('security.voter'));
        }
        $container->setDefinition(SecurityActorResolver::class, new Definition(SecurityActorResolver::class, [$tokens]));
        $container->setAlias(SplitActorResolverInterface::class, $config['actor_resolver'] ?? SecurityActorResolver::class);

        // Audit: a host sink, else AuditKit when installed (BridgePass), else the log.
        $container->setDefinition(PsrLogAuditSink::class, (new Definition(PsrLogAuditSink::class, [$logger]))->addTag('monolog.logger', ['channel' => 'split_kit']));
        $container->setAlias(SplitAuditSinkInterface::class, $config['audit']['sink'] ?? PsrLogAuditSink::class);
        $container->setDefinition(AuditKitSplitAuditSink::class, (new Definition(AuditKitSplitAuditSink::class, [new Reference(BridgePass::AUDITKIT_RECORDER)]))->setAbstract(true));
        $container->setParameter($p . 'auditkit', $config['audit']['sink'] === null && $config['audit']['auditkit']);
        $container->setDefinition(CurrencyKitExponentProvider::class, (new Definition(CurrencyKitExponentProvider::class, [new Reference(BridgePass::CURRENCYKIT_CATALOGUE)]))->setAbstract(true));

        // Application services (public: host code calls them directly).
        $container->setDefinition(SplitOperations::class, (new Definition(SplitOperations::class, [
            new Reference(LedgerStoreInterface::class),
            new Reference(WriteRunnerInterface::class),
            new Reference(SplitAccessGateInterface::class),
            new Reference(SplitActorResolverInterface::class),
            new Reference(SplitAuditSinkInterface::class),
            new Reference(SplitKitConfigProviderInterface::class),
            new Reference(IdGeneratorInterface::class),
            $clock,
            $events,
            $logger,
            new Reference(BridgePass::EXPONENTS, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'split_kit']));
        $container->setDefinition(SplitQueries::class, (new Definition(SplitQueries::class, [
            new Reference(LedgerStoreInterface::class),
            new Reference(SplitAccessGateInterface::class),
            new Reference(SplitActorResolverInterface::class),
            new Reference(SplitKitConfigProviderInterface::class),
        ]))->setPublic(true));
        $container->setDefinition(LedgerMaintenance::class, (new Definition(LedgerMaintenance::class, [
            new Reference(LedgerStoreInterface::class),
            new Reference(WriteRunnerInterface::class),
            new Reference(SplitAccessGateInterface::class),
            new Reference(SplitActorResolverInterface::class),
            new Reference(SplitAuditSinkInterface::class),
            new Reference(SplitKitConfigProviderInterface::class),
            $clock,
            $logger,
        ]))->addTag('monolog.logger', ['channel' => 'split_kit'])->setPublic(true));

        self::scheduler($container, $config['scheduler'], $logger);
        self::commands($container);
    }

    /**
     * The Scheduler bridge: schedule `nowo_split_kit` with {@see PurgeSplitIdempotency}.
     *
     * @param array{enabled: bool, frequency: string} $scheduler
     *
     * @throws InvalidArgumentException when Scheduler or Messenger is not installed
     */
    private static function scheduler(ContainerBuilder $container, array $scheduler, Reference $logger): void
    {
        if (!$scheduler['enabled']) {
            return;
        }
        Requirement::check(interface_exists(ScheduleProviderInterface::class) && interface_exists(MessageBusInterface::class), 'nowo_split_kit.scheduler.enabled needs symfony/scheduler and symfony/messenger.');
        $container->setDefinition(SplitKitPurgeSchedule::class, (new Definition(SplitKitPurgeSchedule::class, [$scheduler['frequency']]))
            ->addTag('scheduler.schedule_provider', ['name' => SplitKitPurgeSchedule::NAME]));
        $container->setDefinition(PurgeSplitIdempotencyHandler::class, (new Definition(PurgeSplitIdempotencyHandler::class, [new Reference(LedgerMaintenance::class), $logger]))
            ->addTag('messenger.message_handler', ['handles' => PurgeSplitIdempotency::class])
            ->addTag('monolog.logger', ['channel' => 'split_kit']));
    }

    /**
     * The console commands.
     */
    private static function commands(ContainerBuilder $container): void
    {
        $container->setDefinition(CommandSupport::class, new Definition(CommandSupport::class, [new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        foreach (self::COMMANDS as $class => $service) {
            $container->setDefinition($class, (new Definition($class, [new Reference($service), new Reference(CommandSupport::class)]))->addTag('console.command'));
        }
    }
}
