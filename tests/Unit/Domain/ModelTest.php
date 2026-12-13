<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Domain;

use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\SplitKitBundle\Domain\Exception\AlreadyVoidedException;
use Nowo\SplitKitBundle\Domain\Exception\AmountOutOfRangeException;
use Nowo\SplitKitBundle\Domain\Exception\CurrencyChangeRefusedException;
use Nowo\SplitKitBundle\Domain\Exception\FactNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\IdempotencyKeyRequiredException;
use Nowo\SplitKitBundle\Domain\Exception\IdempotencyKeyReusedException;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerFullException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerInvariantBrokenException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerLockedException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\MemberHasBalanceException;
use Nowo\SplitKitBundle\Domain\Exception\SamePartyException;
use Nowo\SplitKitBundle\Domain\Exception\SettlementExceedsPendingException;
use Nowo\SplitKitBundle\Domain\Exception\SplitKitException;
use Nowo\SplitKitBundle\Domain\Exception\StaleRevisionException;
use Nowo\SplitKitBundle\Domain\Exception\UnknownMemberException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\DecimalStyle;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Model\Revision;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Money\MinorAmountFormatter;
use Nowo\SplitKitBundle\Domain\Money\MinorAmountParser;
use Nowo\SplitKitBundle\Domain\Support\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function strlen;

final class ModelTest extends TestCase
{
    private const UUID = '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    #[Test]
    public function refsAreExactText(): void
    {
        foreach ([LedgerRef::class, MemberRef::class, ActorRef::class] as $class) {
            $ref = new $class('user-42');
            self::assertSame('user-42', (string) $ref);
            self::assertTrue($ref->equals(new $class('user-42')));
            self::assertFalse($ref->equals(new $class('User-42')));
            foreach (['', ' padded', "tab\t", "zero\u{200B}width", str_repeat('x', 129), "\xFF"] as $bad) {
                try {
                    new $class($bad);
                    self::fail($class . ' accepted an invalid ref.');
                } catch (InvalidValueException $e) {
                    self::assertSame('SPLIT_014', $e->errorCode());
                    self::assertSame(422, $e->httpStatus());
                    self::assertSame(2, $e->exitCode());
                }
            }
        }
        self::assertSame('system', ActorRef::system()->value);
        self::assertLessThan(0, (new MemberRef('B'))->compare(new MemberRef('a')));
        self::assertTrue(ExactText::isValid('Ünïcode', 20));
        self::assertFalse(ExactText::isValid("bidi\u{202E}", 20));
        self::assertFalse(ExactText::isValid("nbsp\u{00A0}", 20));
    }

    #[Test]
    public function freeTextRefusesInvisibleCharacters(): void
    {
        self::assertNull(ExactText::freeText(null, 10, 'label'));
        self::assertSame('Café 😀', ExactText::freeText('Café 😀', 6, 'label'));
        foreach (['', ' x', 'x ', "a\nb", "a\u{200D}b", "a\u{2066}b", "\u{FEFF}a", "\xC3", 'seven!!'] as $bad) {
            try {
                ExactText::freeText($bad, 6, 'label');
                self::fail('Free text accepted.');
            } catch (InvalidValueException $e) {
                self::assertSame(['field' => 'label'], $e->parameters());
            }
        }
    }

    #[Test]
    public function idsAreCanonicalLowercaseUuids(): void
    {
        foreach ([LedgerId::class, MemberId::class, ExpenseId::class, SettlementId::class] as $class) {
            $id = new $class(self::UUID);
            self::assertSame(self::UUID, (string) $id);
            self::assertTrue($id->equals(new $class(self::UUID)));
            foreach ([strtoupper(self::UUID), '{' . self::UUID . '}', str_replace('-', '', self::UUID), '1'] as $bad) {
                try {
                    new $class($bad);
                    self::fail($class . ' accepted ' . $bad);
                } catch (InvalidValueException) {
                }
            }
        }
    }

    #[Test]
    public function smallValueObjects(): void
    {
        self::assertSame('k-1:/ok', (string) new IdempotencyKey('k-1:/ok'));
        self::assertSame('EUR', (string) new CurrencyCode('EUR'));
        self::assertTrue((new CurrencyCode('EUR'))->equals(new CurrencyCode('EUR')));
        self::assertSame(1000, (new MinorUnits(3))->factor());
        self::assertSame(1, (new MinorUnits(0))->factor());
        self::assertSame(2, Revision::first()->next()->value);
        foreach ([
            static fn (): IdempotencyKey => new IdempotencyKey(''),
            static fn (): IdempotencyKey => new IdempotencyKey('with space'),
            static fn (): IdempotencyKey => new IdempotencyKey(str_repeat('k', 256)),
            static fn (): CurrencyCode => new CurrencyCode('eur'),
            static fn (): MinorUnits => new MinorUnits(4),
            static fn (): MinorUnits => new MinorUnits(-1),
            static fn (): Revision => new Revision(0),
        ] as $bad) {
            try {
                $bad();
                self::fail('Invalid value accepted.');
            } catch (InvalidValueException) {
            }
        }
        self::assertSame(SplitAction::View, SplitAction::fromAttribute('SPLIT_VIEW'));
        self::assertNull(SplitAction::fromAttribute('ROLE_ADMIN'));
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: DecimalStyle, 3: int}>
     */
    public static function amounts(): iterable
    {
        yield 'comma' => ['100,01', 2, DecimalStyle::Comma, 10001];
        yield 'dot' => ['100.5', 2, DecimalStyle::Dot, 10050];
        yield 'integer' => ['7', 2, DecimalStyle::Comma, 700];
        yield 'zero exponent' => ['1500', 0, DecimalStyle::Comma, 1500];
        yield 'three' => ['1,234', 3, DecimalStyle::Comma, 1234];
    }

    #[Test]
    #[DataProvider('amounts')]
    public function amountsParseAndFormat(string $text, int $exponent, DecimalStyle $style, int $minor): void
    {
        self::assertSame($minor, MinorAmountParser::parse($text, new MinorUnits($exponent), $style));
        self::assertSame($minor, MinorAmountParser::parse(MinorAmountFormatter::format($minor, new MinorUnits($exponent), $style), new MinorUnits($exponent), $style));
    }

    #[Test]
    public function amountTextIsStrict(): void
    {
        self::assertSame('-0,05', MinorAmountFormatter::format(-5, new MinorUnits(2), DecimalStyle::Comma));
        self::assertSame('-12', MinorAmountFormatter::format(-12, new MinorUnits(0), DecimalStyle::Dot));
        foreach (['1.5', '1,555', '-1', '1e3', ' 1', '', ',5', '1,', '1 000'] as $bad) {
            try {
                MinorAmountParser::parse($bad, new MinorUnits(2), DecimalStyle::Comma);
                self::fail('Parsed ' . $bad);
            } catch (AmountOutOfRangeException) {
            }
        }
        $this->expectException(AmountOutOfRangeException::class);
        MinorAmountParser::parse('1,5', new MinorUnits(0), DecimalStyle::Comma);
    }

    /**
     * @return iterable<string, array{0: SplitKitException, 1: string, 2: int, 3: int}>
     */
    public static function exceptions(): iterable
    {
        yield 'SPLIT_001' => [new LedgerNotFoundException(), 'SPLIT_001', 404, 2];
        yield 'SPLIT_002' => [new UnknownMemberException('payer'), 'SPLIT_002', 422, 2];
        yield 'SPLIT_004' => [new AmountOutOfRangeException(5), 'SPLIT_004', 422, 2];
        yield 'SPLIT_005' => [new StaleRevisionException(3), 'SPLIT_005', 409, 3];
        yield 'SPLIT_006' => [new AlreadyVoidedException(), 'SPLIT_006', 409, 3];
        yield 'SPLIT_007' => [new SettlementExceedsPendingException(10), 'SPLIT_007', 422, 2];
        yield 'SPLIT_008' => [new IdempotencyKeyReusedException(), 'SPLIT_008', 422, 2];
        yield 'SPLIT_009' => [new LedgerLockedException(), 'SPLIT_009', 409, 3];
        yield 'SPLIT_010' => [new CurrencyChangeRefusedException(), 'SPLIT_010', 409, 3];
        yield 'SPLIT_011' => [new MemberHasBalanceException(-5), 'SPLIT_011', 409, 3];
        yield 'SPLIT_012' => [new SamePartyException(), 'SPLIT_012', 422, 2];
        yield 'SPLIT_013' => [new LedgerInvariantBrokenException(), 'SPLIT_013', 500, 1];
        yield 'SPLIT_014' => [new InvalidValueException('x'), 'SPLIT_014', 422, 2];
        yield 'SPLIT_015' => [new LedgerFullException(2), 'SPLIT_015', 409, 3];
        yield 'SPLIT_016' => [new FactNotFoundException('expense'), 'SPLIT_016', 404, 2];
        yield 'SPLIT_017' => [new IdempotencyKeyRequiredException(), 'SPLIT_017', 422, 2];
        yield 'ACCESS_001' => [new AccessDeniedException(true), 'ACCESS_001', 404, 4];
        yield 'ACCESS_002' => [new AccessDeniedException(false), 'ACCESS_002', 403, 4];
    }

    #[Test]
    #[DataProvider('exceptions')]
    public function exceptionsCarryStableCodes(SplitKitException $e, string $code, int $status, int $exit): void
    {
        self::assertSame($code, $e->errorCode());
        self::assertSame($status, $e->httpStatus());
        self::assertSame($exit, $e->exitCode());
        self::assertStringStartsWith('split_kit.error.', $e->getMessage());
    }

    #[Test]
    public function settingsAreClamped(): void
    {
        $settings = new SplitKitSettings(0, 0, 0, 99, -1, 5);
        self::assertSame(1, $settings->maxAmountMinor);
        self::assertSame(1, $settings->maxParticipants);
        self::assertSame(2, $settings->maxMembersPerLedger);
        self::assertSame(16, $settings->exactMaxMembers);
        self::assertSame(0, $settings->voidWindowSeconds);
        self::assertSame(SplitKitSettings::MIN_IDEMPOTENCY_TTL, $settings->idempotencyTtlSeconds);
        self::assertTrue((new SplitKitSettings())->requiresKey(OperationName::RecordSettlement));
        self::assertFalse((new SplitKitSettings())->requiresKey(OperationName::CreateExpense));
    }

    #[Test]
    public function canonicalJsonIsOrderIndependent(): void
    {
        self::assertSame(CanonicalJson::hash(['b' => 1, 'a' => ['y' => 2, 'x' => null]]), CanonicalJson::hash(['a' => ['x' => null, 'y' => 2], 'b' => 1]));
        self::assertNotSame(CanonicalJson::hash(['a' => [1, 2]]), CanonicalJson::hash(['a' => [2, 1]]));
        self::assertSame(64, strlen(CanonicalJson::hash([])));
    }
}
