<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection;

use DateInterval;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

use function is_array;
use function is_string;

/**
 * The strict configuration tree of `nowo_split_kit` (contract section 16, REQ-SF-006). Unknown keys are refused;
 * ranges fail the container build. `ui` and `api` arrive in 0.2 (their `enabled` flags are accepted and must stay
 * false in 0.1).
 */
final class ConfigurationTree
{
    /**
     * Defines the tree under the root node.
     */
    public static function define(ArrayNodeDefinition $root): void
    {
        $operations = array_map(static fn (OperationName $operation): string => $operation->value, OperationName::cases());
        $root
            ->children()
                ->arrayNode('doctrine')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('connection')->info('DBAL connection of the bundle tables (env-only).')->defaultValue('default')->cannotBeEmpty()->end()
                        ->scalarNode('entity_manager')->info('Entity manager that maps the tables (schema tools, migrations); null = the default one.')->defaultNull()->end()
                        ->scalarNode('table_prefix')
                            ->defaultValue('nowo_')
                            ->validate()
                                ->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || preg_match('/\A([a-z][a-z0-9_]{0,15})?\z/D', $prefix) !== 1)
                                ->thenInvalid('nowo_split_kit.doctrine.table_prefix must match ^[a-z][a-z0-9_]{0,15}$ or be empty.')
                            ->end()
                        ->end()
                        ->enumNode('mapping')->values(['attribute', 'xml'])->defaultValue('attribute')->info('attribute (standard host) or xml (DDD host).')->end()
                    ->end()
                ->end()
                ->arrayNode('transaction')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_replays')->min(0)->max(10)->defaultValue(3)->end()
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_amount_minor')->min(1)->max(999_999_999_999)->defaultValue(99_999_999_999)->end()
                        ->integerNode('max_participants')->min(1)->max(1_000)->defaultValue(200)->end()
                        ->integerNode('max_members_per_ledger')->min(2)->max(10_000)->defaultValue(500)->end()
                    ->end()
                ->end()
                ->arrayNode('transfers')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('exact_max_members')->min(0)->max(16)->defaultValue(12)->info('Exact minimum transfers up to this many non-zero balances; greedy above (Q-SPL-2).')->end()
                    ->end()
                ->end()
                ->arrayNode('settlement')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('cap')->values(['pending_pair'])->defaultValue('pending_pair')->info('min(debt of the payer, credit of the receiver) (Q-SPL-3).')->end()
                        ->scalarNode('void_window')
                            ->defaultValue('PT24H')
                            ->validate()
                                ->ifTrue(static fn (mixed $window): bool => self::seconds($window) === null)
                                ->thenInvalid('nowo_split_kit.settlement.void_window must be an ISO 8601 duration (days, hours, minutes, seconds), e.g. PT24H.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('members')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('leave_requires_zero')->defaultTrue()->end()
                    ->end()
                ->end()
                ->arrayNode('idempotency')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('required_for')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifNotInArray($operations)
                                    ->thenInvalid('nowo_split_kit.idempotency.required_for: unknown operation %s.')
                                ->end()
                            ->end()
                            ->defaultValue([OperationName::RecordSettlement->value])
                        ->end()
                        ->scalarNode('ttl')
                            ->info('null = records live as long as their ledger (Q-SPL-7); else an ISO 8601 duration of at least P30D.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $ttl): bool => $ttl !== null && (self::seconds($ttl) ?? 0) < 30 * 86_400)
                                ->thenInvalid('nowo_split_kit.idempotency.ttl must be null or an ISO 8601 duration of at least P30D.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('audit')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('auditkit')->defaultTrue()->info('Record writes in AuditKit\'s action log when it is installed.')->end()
                        ->scalarNode('sink')->defaultNull()->info('Service id of a SplitAuditSinkInterface; null = AuditKit or the log.')->end()
                        ->booleanNode('require_reason_after_settlement')->defaultTrue()->end()
                    ->end()
                ->end()
                ->arrayNode('security')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('manager_roles')->scalarPrototype()->end()->defaultValue([])->info('Roles of ledger managers (default: nobody, Q-SPL-4).')->end()
                        ->scalarNode('access_checker')->defaultNull()->info('Service id of a SplitKitAccessCheckerInterface.')->end()
                        ->booleanNode('allow_unauthenticated')->defaultFalse()->info('Demos only: HTTP calls without a security user use canForActor().')->end()
                    ->end()
                ->end()
                ->scalarNode('actor_resolver')->defaultNull()->info('Service id of a SplitActorResolverInterface (a SplitUserActorResolverInterface also maps security users to actors).')->end()
                ->scalarNode('config_provider')->defaultNull()->info('Service id of a SplitKitConfigProviderInterface (REQ-RUNTIME-004).')->end()
                ->arrayNode('scheduler')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('frequency')->defaultValue('1 day')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->arrayNode('ui')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->info('Pages arrive in 0.2.0.')->end()
                    ->end()
                ->end()
                ->arrayNode('api')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->info('JSON API arrives in 0.2.0.')->end()
                        ->scalarNode('prefix')->defaultValue('/api')->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && ((is_array($config['ui'] ?? null) && ($config['ui']['enabled'] ?? false) === true) || (is_array($config['api'] ?? null) && ($config['api']['enabled'] ?? false) === true)))
                ->thenInvalid('nowo_split_kit.ui and nowo_split_kit.api arrive in 0.2.0; keep enabled: false.')
            ->end();
    }

    /**
     * Seconds of an ISO 8601 duration with days, hours, minutes and seconds only, or null.
     */
    public static function seconds(mixed $duration): ?int
    {
        if (!is_string($duration) || preg_match('/\AP(\d+D)?(T(\d+H)?(\d+M)?(\d+S)?)?\z/D', $duration) !== 1 || $duration === 'P' || str_ends_with($duration, 'T')) {
            return null;
        }
        $interval = new DateInterval($duration);

        return ((int) $interval->d * 86_400) + ($interval->h * 3_600) + ($interval->i * 60) + $interval->s;
    }
}
