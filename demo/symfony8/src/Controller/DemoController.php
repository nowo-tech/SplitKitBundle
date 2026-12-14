<?php

declare(strict_types=1);

namespace App\Controller;

use App\Demo\DemoLedger;
use App\Form\ExpenseType;
use App\Form\LoginType;
use App\Form\SettlementType;
use LogicException;
use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Input\ParticipantInput;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Application\View\BalanceView;
use Nowo\SplitKitBundle\Domain\Exception\SplitKitException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\DecimalStyle;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;
use Nowo\SplitKitBundle\Domain\Money\MinorAmountFormatter;
use Nowo\SplitKitBundle\Domain\Money\MinorAmountParser;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\UiKitBundle\View\AuthPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function in_array;
use function array_map;
use function array_values;
use function implode;
use function str_replace;
use function trim;

/**
 * Demo pages (the bundle's own UI arrives in 0.2.0): the ledger page with balances, suggested transfers, expenses and
 * settlements, the "add an expense" and "record a settlement" forms, and the form login. Every call into the bundle
 * goes through SplitContext::http() with the logged-in username as actor, so the bundle's access rules decide: a
 * member sees and writes the ledger, a manager (ROLE_ADMIN) sees everything, anybody else gets the bundle's 404 / 403.
 */
final class DemoController extends AbstractController
{
    private const LIST_LIMIT = 50;

    /**
     * Builds the controller.
     */
    public function __construct(
        private readonly SplitQueries $queries,
        private readonly SplitOperations $operations,
        private readonly DemoLedger $demo,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/', name: 'demo_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        return $this->show($request);
    }

    #[Route('/expenses', name: 'demo_expense_add', methods: ['POST'])]
    public function addExpense(Request $request): Response
    {
        $this->demo->ensure();
        try {
            $balances = $this->queries->balances(DemoLedger::ref(), $this->context());
        } catch (SplitKitException $e) {
            return $this->denied($e);
        }
        $form = $this->expenseForm($balances)->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->show($request, $form);
        }
        /** @var array{label?: ?string, amount: string, payer: string, participants: list<string>} $data */
        $data = $form->getData();
        try {
            $label = trim((string) ($data['label'] ?? ''));
            $this->operations->createExpense(
                DemoLedger::ref(),
                new ExpenseInput(
                    payer: new MemberRef($data['payer']),
                    totalMinor: $this->minor($data['amount'], $balances->minorUnits),
                    mode: SplitMode::Equal,
                    participants: array_map(static fn (string $ref): ParticipantInput => new ParticipantInput(new MemberRef($ref)), $data['participants']),
                    label: '' === $label ? null : $label,
                ),
                null,
                $this->context(),
            );
            $this->addFlash('success', 'Expense added.');
        } catch (SplitKitException|TransientStorageFailure $e) {
            $this->addFlash('error', $this->message($e));
        }

        return $this->redirectToRoute('demo_home');
    }

    #[Route('/settlements', name: 'demo_settlement_add', methods: ['POST'])]
    public function addSettlement(Request $request): Response
    {
        $this->demo->ensure();
        try {
            $balances = $this->queries->balances(DemoLedger::ref(), $this->context());
        } catch (SplitKitException $e) {
            return $this->denied($e);
        }
        $form = $this->settlementForm($balances)->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->show($request, null, $form);
        }
        /** @var array{from: string, to: string, amount: string, note?: ?string, key: string} $data */
        $data = $form->getData();
        try {
            $note   = trim((string) ($data['note'] ?? ''));
            $result = $this->operations->recordSettlement(
                DemoLedger::ref(),
                new SettlementInput(new MemberRef($data['from']), new MemberRef($data['to']), $this->minor($data['amount'], $balances->minorUnits), '' === $note ? null : $note),
                new IdempotencyKey($data['key']),
                $this->context(),
            );
            $this->addFlash('success', $result->replayed ? 'This settlement was already recorded (same idempotency key); nothing changed.' : 'Settlement recorded.');
        } catch (SplitKitException|TransientStorageFailure $e) {
            $this->addFlash('error', $this->message($e));
        }

        return $this->redirectToRoute('demo_home');
    }

    #[Route('/login', name: 'demo_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth): Response
    {
        $form  = $this->createForm(LoginType::class, null, [
            'action'        => $this->generateUrl('demo_login'),
            'last_username' => $auth->getLastUsername(),
            'target_path'   => $this->generateUrl('demo_home'),
        ]);
        $error = $auth->getLastAuthenticationError();

        return $this->render('@NowoUiKit/page/auth.html.twig', ['page' => new AuthPage(
            'Sign in',
            $form->createView(),
            'Demo users: alice, bob and carol (members of the ledger), dave (signed in, not a member) and admin (ledger manager). Password "demo".',
            'Split Kit demo',
            $error !== null ? 'The username or password is incorrect.' : null,
            'Sign in',
            formAttributes: ['data-turbo' => 'false', 'data-testid' => 'login-form'],
            documentTitle: 'Sign in',
        )], new Response(status: $error !== null ? 401 : 200));
    }

    /**
     * Logout is a POST with a CSRF token (the firewall handles it; a GET answers 405).
     */
    #[Route('/logout', name: 'demo_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new LogicException('Handled by the firewall.');
    }

    /**
     * The sign-out button of the top bar: a nameless form posting `_csrf_token` (token id `logout`) to the firewall.
     */
    public function logoutForm(): Response
    {
        $factory = $this->container->get('form.factory');
        \assert($factory instanceof FormFactoryInterface);
        $form = $factory->createNamed('', FormType::class, null, [
            'action'          => $this->generateUrl('demo_logout'),
            'method'          => 'POST',
            'csrf_field_name' => '_csrf_token',
            'csrf_token_id'   => 'logout',
            'attr'            => ['data-turbo' => 'false', 'data-testid' => 'logout-form'],
        ]);

        return $this->render('demo/_logout.html.twig', ['form' => $form->createView()]);
    }

    /**
     * The ledger page; a form passed in is the invalid one of a POST (answered with 422).
     */
    private function show(Request $request, ?FormInterface $expenseForm = null, ?FormInterface $settlementForm = null): Response
    {
        $this->demo->ensure();
        $context = $this->context();
        try {
            $balances    = $this->queries->balances(DemoLedger::ref(), $context);
            $expenses    = $this->queries->expenses(DemoLedger::ref(), null, self::LIST_LIMIT, $context)->items;
            $settlements = $this->queries->settlements(DemoLedger::ref(), null, self::LIST_LIMIT, $context)->items;
        } catch (SplitKitException $e) {
            return $this->denied($e);
        }

        $labels = [];
        foreach ($balances->balances as $member) {
            $labels[$member->memberRef] = $member->label ?? $member->memberRef;
        }
        $label = static fn (string $ref): string => $labels[$ref] ?? $ref;
        $money = fn (int $minor): string => $this->money($minor, $balances);

        $rows = [];
        foreach ($balances->balances as $member) {
            $rows[] = [
                'ref'    => $member->memberRef,
                'label'  => $label($member->memberRef),
                'status' => $member->status->value,
                'net'    => $member->netMinor,
                'amount' => $money(abs($member->netMinor)),
                'state'  => $member->netMinor > 0 ? 'is owed' : ($member->netMinor < 0 ? 'owes' : 'settled up'),
            ];
        }
        $transfers = array_map(static fn ($transfer): array => [
            'from'   => $label($transfer->from->value),
            'to'     => $label($transfer->to->value),
            'amount' => $money($transfer->amountMinor),
        ], $balances->suggested->transfers);
        $expenseRows = array_map(static fn ($expense): array => [
            'label'  => $expense->current->label ?? '(no label)',
            'payer'  => $label($expense->current->payerRef),
            'total'  => $money($expense->current->totalMinor),
            'mode'   => $expense->current->mode->value,
            'date'   => $expense->createdAt->format('Y-m-d'),
            'status' => $expense->status->value,
            'shares' => implode(', ', array_map(static fn ($share): string => $label($share->memberRef) . ' ' . $money($share->amountMinor), $expense->current->shares)),
        ], $expenses);
        $settlementRows = array_map(static fn ($settlement): array => [
            'from'   => $label($settlement->fromRef),
            'to'     => $label($settlement->toRef),
            'amount' => $money($settlement->amountMinor),
            'note'   => $settlement->note,
            'status' => $settlement->status->value,
            'date'   => $settlement->recordedAt->format('Y-m-d'),
        ], $settlements);

        $expenseForm ??= $this->expenseForm($balances);
        $settlementForm ??= $this->settlementForm($balances);

        return $this->render('demo/home.html.twig', [
            'ledger'          => ['ref' => $balances->ledgerRef, 'currency' => $balances->currency, 'revision' => $balances->ledgerRevision],
            'balances'        => $rows,
            'transfers'       => $transfers,
            'minimal'         => $balances->suggested->minimal,
            'expenses'        => $expenseRows,
            'settlements'     => $settlementRows,
            'expense_form'    => $expenseForm->createView(),
            'settlement_form' => $settlementForm->createView(),
            'worker'          => $request->server->has('FRANKENPHP_WORKER'),
        ], new Response(status: ($expenseForm->isSubmitted() && !$expenseForm->isValid()) || ($settlementForm->isSubmitted() && !$settlementForm->isValid()) ? 422 : 200));
    }

    private function expenseForm(BalanceView $balances): FormInterface
    {
        $members = $this->memberChoices($balances);

        return $this->createForm(ExpenseType::class, [
            'payer'        => in_array($this->me(), array_values($members), true) ? $this->me() : (array_values($members)[0] ?? null),
            'participants' => array_values($members),
        ], [
            'action'   => $this->generateUrl('demo_expense_add'),
            'members'  => $members,
            'currency' => $balances->currency,
            'exponent' => $balances->minorUnits,
        ]);
    }

    private function settlementForm(BalanceView $balances): FormInterface
    {
        $members = $this->memberChoices($balances);
        $refs    = array_values($members);
        // Prefill from the suggested transfers: one of the logged-in member's own debts first, else the first one.
        $suggested = $balances->suggested->transfers;
        $pick      = null;
        foreach ($suggested as $transfer) {
            if ($transfer->from->value === $this->me()) {
                $pick = $transfer;
                break;
            }
        }
        $pick ??= $suggested[0] ?? null;

        return $this->createForm(SettlementType::class, [
            'from'   => $pick?->from->value ?? ($refs[0] ?? null),
            'to'     => $pick?->to->value ?? ($refs[1] ?? null),
            'amount' => $pick !== null ? MinorAmountFormatter::format($pick->amountMinor, new MinorUnits($balances->minorUnits), DecimalStyle::Comma) : null,
            // One idempotency key per render of the form: a double submit of this page replays, never pays twice.
            'key'    => Uuid::v7()->toRfc4122(),
        ], [
            'action'   => $this->generateUrl('demo_settlement_add'),
            'members'  => $members,
            'currency' => $balances->currency,
            'exponent' => $balances->minorUnits,
        ]);
    }

    /**
     * @return array<string, string> label => member ref of the active members
     */
    private function memberChoices(BalanceView $balances): array
    {
        $choices = [];
        foreach ($balances->balances as $member) {
            if ('active' === $member->status->value) {
                $choices[$member->label ?? $member->memberRef] = $member->memberRef;
            }
        }

        return $choices;
    }

    private function me(): ?string
    {
        return $this->getUser()?->getUserIdentifier();
    }

    private function context(): SplitContext
    {
        return SplitContext::http(new ActorRef($this->me() ?? throw $this->createAccessDeniedException()));
    }

    /**
     * "24,50" or "24.50" to minor units with integer arithmetic only (the bundle's parser).
     */
    private function minor(string $text, int $exponent): int
    {
        return MinorAmountParser::parse(str_replace(',', '.', trim($text)), new MinorUnits($exponent), DecimalStyle::Dot);
    }

    private function money(int $minor, BalanceView $balances): string
    {
        return MinorAmountFormatter::format($minor, new MinorUnits($balances->minorUnits), DecimalStyle::Comma) . ' ' . $balances->currency;
    }

    /**
     * The bundle's message (domain NowoSplitKitBundle) with its error code; a lock conflict gets its own text.
     */
    private function message(Throwable $e): string
    {
        if ($e instanceof SplitKitException) {
            $placeholders = [];
            foreach ($e->parameters() as $name => $value) {
                $placeholders['%' . $name . '%'] = $value;
            }

            return '[' . $e->errorCode() . '] ' . $this->translator->trans($e->getMessage(), $placeholders, 'NowoSplitKitBundle');
        }

        return $this->translator->trans('split_kit.error.conflict_retry', [], 'NowoSplitKitBundle');
    }

    /**
     * The bundle refused the read: 404 for a user that cannot see the ledger (hidden), 403 otherwise.
     */
    private function denied(SplitKitException $e): Response
    {
        return $this->render('demo/denied.html.twig', ['message' => $this->message($e), 'status' => $e->httpStatus()], new Response(status: $e->httpStatus()));
    }
}
