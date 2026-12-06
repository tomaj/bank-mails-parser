<?php

declare(strict_types=1);

namespace Tomaj\BankMailsParser\Tests\Parser;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tomaj\BankMailsParser\Exception\InvalidEmailFormatException;
use Tomaj\BankMailsParser\MailContent;
use Tomaj\BankMailsParser\Parser\ParserInterface;
use Tomaj\BankMailsParser\Parser\ParsesBankMail;
use Tomaj\BankMailsParser\ValueObject\Money;

final class ParsesBankMailTest extends TestCase
{
    #[Test]
    public function tryParseDoesNotHideTypeErrors(): void
    {
        $parser = new TraitProbeParser();

        $this->expectException(\TypeError::class);
        $parser->tryParse('type');
    }

    #[Test]
    public function missingCaptureIsAFormatError(): void
    {
        $parser = new TraitProbeParser();

        $this->expectException(InvalidEmailFormatException::class);
        $parser->missingGroup();
    }

    #[Test]
    public function tryParseSwallowsArgumentValueAndDateErrors(): void
    {
        $parser = new TraitProbeParser();

        self::assertNull($parser->tryParse('invalid-argument'));
        self::assertNull($parser->tryParse('value-error'));
        self::assertNull($parser->tryParse('date-malformed'));
    }

    #[Test]
    public function emptyOptionalGroupIsNull(): void
    {
        $parser = new TraitProbeParser();

        self::assertNull($parser->optional(''));
        self::assertNull($parser->optional(null));
        self::assertSame('12', $parser->optional('12'));
    }

    #[Test]
    public function accountNormalizationTrimsAndCollapsesSpaces(): void
    {
        $parser = new TraitProbeParser();

        self::assertSame('SK12', $parser->account(" \t SK12 \t"));
        self::assertSame('SK 12', $parser->account("SK\u{00A0}\u{00A0}12"));
    }

    #[Test]
    public function failedRegularExpressionIsAFormatErrorWithThePcreReason(): void
    {
        $parser = new TraitProbeParser();

        try {
            $parser->matches('/./u', "\xff");
            self::fail('A PCRE failure must not look like "no match"');
        } catch (InvalidEmailFormatException $exception) {
            self::assertSame(
                'Parser ' . TraitProbeParser::class . ': Regular expression failed: Malformed UTF-8 characters, possibly incorrectly encoded',
                $exception->getMessage(),
            );
        }
    }

    #[Test]
    public function unparsedTransactionsAreListedAfterTheSentence(): void
    {
        $parser = new TraitProbeParser();
        $previous = new \RuntimeException('first');

        try {
            $parser->failTransactions(['first error', 'second error'], $previous);
            self::fail('Errors must be reported');
        } catch (InvalidEmailFormatException $exception) {
            self::assertSame(
                'Parser ' . TraitProbeParser::class . ': Could not parse every transaction: first error; second error',
                $exception->getMessage(),
            );
            self::assertSame($previous, $exception->getPrevious());
        }

        self::assertSame([], $parser->failTransactions([]));
    }

    #[Test]
    public function balanceKeepsTheSignFromItsOwnCapture(): void
    {
        $parser = new TraitProbeParser();
        $pattern = '/zostatok: ([+-]) (\d+,\d{2}) ([A-Z]{3})/u';

        self::assertSame('-12.50 EUR', $parser->balance('zostatok: - 12,50 EUR', $pattern)?->format());
        self::assertSame('12.50 EUR', $parser->balance('zostatok: + 12,50 EUR', $pattern)?->format());
        self::assertNull($parser->balance('nothing here', $pattern));
    }

    #[Test]
    public function balanceChainChecksEveryTransactionAfterTheFirst(): void
    {
        $parser = new TraitProbeParser();
        $eur = static fn(string $amount): Money => Money::fromDecimalString($amount, 'EUR');
        $tx = static fn(?Money $money): MailContent => new MailContent(money: $money);

        // 10.00 + 5.00 = 15.00, 15.00 - 3.00 = 12.00
        $parser->balanceChain(
            [$eur('10.00'), $eur('15.00'), $eur('12.00')],
            [$tx($eur('10.00')), $tx($eur('5.00')), $tx($eur('-3.00'))],
        );

        $broken = [
            'second balance does not add up' => [[$eur('10.00'), $eur('16.00')], [$tx($eur('1.00')), $tx($eur('5.00'))]],
            'third balance does not add up' => [
                [$eur('10.00'), $eur('15.00'), $eur('13.00')],
                [$tx($eur('1.00')), $tx($eur('5.00')), $tx($eur('-3.00'))],
            ],
            'transaction without an amount' => [[$eur('10.00'), $eur('15.00')], [$tx($eur('1.00')), $tx(null)]],
            'balance in another currency' => [
                [$eur('10.00'), Money::fromDecimalString('15.00', 'CZK')],
                [$tx($eur('1.00')), $tx($eur('5.00'))],
            ],
            'amount in another currency' => [
                [$eur('10.00'), $eur('15.00')],
                [$tx($eur('1.00')), $tx(Money::fromDecimalString('5.00', 'CZK'))],
            ],
            'missing balance' => [[$eur('10.00'), null], [$tx($eur('1.00')), $tx($eur('5.00'))]],
            'missing first balance' => [[null, $eur('15.00')], [$tx($eur('1.00')), $tx($eur('5.00'))]],
        ];
        foreach ($broken as $case => [$balances, $parsed]) {
            try {
                $parser->balanceChain($balances, $parsed);
                self::fail($case . ' must be rejected');
            } catch (InvalidEmailFormatException $exception) {
                self::assertStringContainsString(
                    str_starts_with($case, 'missing') ? 'missing a balance line' : 'Balance does not match',
                    $exception->getMessage(),
                    $case,
                );
            }
        }
    }

    #[Test]
    public function unknownCurrencyOrUnreadableAmountIsNoMoney(): void
    {
        $parser = new TraitProbeParser();

        self::assertNull($parser->optionalMoney('1,00', 'XYZ'));
        self::assertNull($parser->optionalMoney('1,00', '1000'));
        self::assertNull($parser->optionalMoney('abc', 'EUR'));
        self::assertSame('1.00 EUR', $parser->optionalMoney('1,00', 'eur')?->format());
    }

    #[Test]
    public function contentWithoutAHeaderIsOneChunk(): void
    {
        $parser = new TraitProbeParser();

        self::assertSame(["no header\nhere"], $parser->split("no header\nhere", '/^HEADER/m'));
        self::assertSame(["\xff"], $parser->split("\xff", '/HEADER/u'), 'A failed header search keeps the content whole');
    }

    #[Test]
    public function freeTextContinuationLinesAreBlankedOrDropped(): void
    {
        $parser = new TraitProbeParser();
        $content = "Účel platby: x\nfoo bar\n\nVariabilní symbol: 1";

        $masked = $parser->mask($content);
        self::assertSame(strlen($content), strlen($masked));
        self::assertSame(str_repeat(' ', strlen('Účel platby: x')) . "\n" . str_repeat(' ', 7) . "\n\nVariabilní symbol: 1", $masked);
        self::assertSame("\nVariabilní symbol: 1", $parser->strip($content));
    }

    #[Test]
    public function onlyLinesWithAColonADateWordOrADigitCanBeBankLines(): void
    {
        $parser = new TraitProbeParser();

        self::assertFalse($parser->couldBeBank('just words'));
        self::assertTrue($parser->couldBeBank('words 12'));
        self::assertTrue($parser->couldBeBank("\u{0663}"), 'Unicode digits count, like \d in the bank-line patterns');
        self::assertTrue($parser->couldBeBank('label: words'));
        self::assertTrue($parser->couldBeBank('Dne words'));
        self::assertTrue($parser->couldBeBank('dňa words'));
    }

    #[Test]
    public function tatraBalanceClosesOnlyTatraFields(): void
    {
        $parser = new TraitProbeParser();
        $balance = 'aktualny zostatok: 142,11 EUR';

        self::assertTrue($parser->closes($balance, 'tatra-message'));
        self::assertTrue($parser->closes($balance, 'tatra-description'));
        self::assertFalse($parser->closes($balance, 'purpose'));
        self::assertFalse($parser->closes($balance, 'sk-message'));
        self::assertTrue($parser->closes('Variabilní symbol: 123', 'purpose'));
        self::assertTrue($parser->closes('Účet protistrany: 123-456/0300', 'purpose'));
    }

    #[Test]
    public function tatraBalanceLineHasTheBankShape(): void
    {
        $parser = new TraitProbeParser();
        $closing = [
            'aktualny zostatok: 142,11 EUR',
            'uctovny zostatok:142,11EUR',
            "  disponibilny zostatok \t: \t-1 234,56 \t eur \t",
            'aktualny zostatok: - 5,00 EUR',
            'aktualny zostatok: -5,00 EUR',
            'aktualny zostatok:+5,00 EUR',
        ];
        foreach ($closing as $line) {
            self::assertTrue($parser->closes($line, 'tatra-message'), $line);
        }

        $notClosing = [
            'zostatok: 142,11 EUR',
            ': 142,11 EUR',
            'aktualny zostatok 142,11 EUR',
            'aktualny zostatok: EUR',
            'aktualny zostatok: 142 EUR',
            'aktualny zostatok: 142,11',
            'aktualny zostatok: 142,11 EURO',
            'aktualny zostatok: 142,11 EUR.',
            'text aktualny zostatok: 142,11 EUR',
        ];
        foreach ($notClosing as $line) {
            self::assertFalse($parser->closes($line, 'tatra-message'), $line);
        }
    }

    #[Test]
    public function balanceSentenceHasTheBankShape(): void
    {
        $parser = new TraitProbeParser();
        $cz = 'Zůstatek na účtu po zaúčtování transakce:';
        $sk = 'Zostatok na účte po zaúčtovaní sumy platobnej operácie:';
        $closing = [
            $cz . ' +1 234,56 CZK.',
            " \t" . $cz . '- 5,00 CZK. ',
            $cz . " \t-5,00\tCZK.",
            $sk . ' +12,00 EUR',
            $sk . ' -12,00 EUR.',
            $sk . "+12,00EUR\t",
        ];
        foreach ($closing as $line) {
            self::assertTrue($parser->closes($line, 'message'), $line);
        }

        $notClosing = [
            $cz . ' +1,00 CZK',
            $cz . ' 1,00 CZK.',
            $cz . ' +1,00.',
            $cz . ' +1 CZK.',
            $cz . ' CZK.',
            $cz . ' +1,00 CZK. text',
            'text ' . $cz . ' +1,00 CZK.',
            'Zůstatek: +1,00 CZK.',
            $sk . ' 12,00 EUR',
            $sk . ' +12,00 EURO',
        ];
        foreach ($notClosing as $line) {
            self::assertFalse($parser->closes($line, 'message'), $line);
        }
    }

    #[Test]
    public function symbolLineHasTheBankShape(): void
    {
        $parser = new TraitProbeParser();
        $closing = ['Variabilní symbol: 123', " konstantní symbol \t:0308 ", "Specifický symbol:\t42\t"];
        foreach ($closing as $line) {
            self::assertTrue($parser->closes($line, 'message'), $line);
        }

        $notClosing = ['Variabilní symbol: 12a', 'Variabilní symbol:', 'symbol: 123', 'text variabilní symbol: 1', 'Variabilní symbol 123'];
        foreach ($notClosing as $line) {
            self::assertFalse($parser->closes($line, 'message'), $line);
        }
    }

    #[Test]
    public function accountLineHasTheBankShape(): void
    {
        $parser = new TraitProbeParser();
        $closing = [
            'Účet protistrany: 123-456/0300',
            'protiúčet:123/0300',
            'protiúčet : 123/0300',
            " \tZ účtu \t: \tCZ65 0800 0000 1920 0014 5399 \t",
            'účet protistrany/IBAN: SK3112000000198742637541',
        ];
        foreach ($closing as $line) {
            self::assertTrue($parser->closes($line, 'purpose'), $line);
        }

        $notClosing = [
            'účet: 123/0300',
            'protiúčet: 123',
            'text protiúčet: 123/0300',
            'protiúčet nebol uvedený',
            'správa pre protiúčet',
            'z účtu: 123/0300 a ďalší text',
        ];
        foreach ($notClosing as $line) {
            self::assertFalse($parser->closes($line, 'purpose'), $line);
        }
    }
}

final class TraitProbeParser implements ParserInterface
{
    use ParsesBankMail;

    #[\Override]
    public function supports(string $content, ?string $sender = null, ?string $subject = null): bool
    {
        return true;
    }

    #[\Override]
    public function parse(string $content): MailContent
    {
        if ($content === 'type') {
            throw new \TypeError('bad');
        }
        if ($content === 'invalid-argument') {
            throw new \InvalidArgumentException('bad');
        }
        if ($content === 'value-error') {
            throw new \ValueError('bad');
        }
        if ($content === 'date-malformed') {
            throw new \DateMalformedStringException('bad');
        }

        return new MailContent();
    }

    public function missingGroup(): string
    {
        return $this->group([], 0);
    }

    public function optional(mixed $value): ?string
    {
        return $this->optionalGroup(is_string($value) ? [1 => $value] : [], 1);
    }

    public function account(string $value): string
    {
        return $this->normalizeAccount($value);
    }

    /**
     * @param array<int|string, string>|null $matches
     */
    public function matches(string $pattern, string $subject, ?array &$matches = null): bool
    {
        return $this->matched($pattern, $subject, $matches);
    }

    /**
     * @param list<string> $errors
     *
     * @return list<MailContent>
     */
    public function failTransactions(array $errors, ?\Throwable $previous = null): array
    {
        return $this->transactionsOrFail([], $errors, $previous);
    }

    public function optionalMoney(string $amount, string $currency): ?Money
    {
        return $this->moneyOrNull($amount, $currency, ',');
    }

    public function balance(string $chunk, string $pattern): ?Money
    {
        return $this->balanceAmount($chunk, $pattern);
    }

    /**
     * @param list<?Money> $balances
     * @param list<MailContent> $parsed
     */
    public function balanceChain(array $balances, array $parsed): void
    {
        $this->assertBalanceChain($balances, $parsed);
    }

    /**
     * @return list<string>
     */
    public function split(string $content, string $pattern): array
    {
        return $this->splitOutsideFreeText($content, $pattern);
    }

    public function mask(string $content): string
    {
        return $this->maskFreeText($content);
    }

    public function strip(string $content): string
    {
        return $this->withoutFreeText($content);
    }

    public function couldBeBank(string $line): bool
    {
        return $this->couldBeBankLine($line);
    }

    public function closes(string $line, string $kind): bool
    {
        return $this->isBankCloser($line, $kind);
    }
}
