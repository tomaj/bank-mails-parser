<?php
declare(strict_types=1);

namespace Tomaj\BankMailsParser\Tests\Parser\TatraBanka;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tomaj\BankMailsParser\Parser\TatraBanka\TatraBankaMailDecryptor;

/**
 * The passphrase of the PGP key stays out of dumps and error traces (issue #51).
 */
#[CoversClass(TatraBankaMailDecryptor::class)]
class TatraBankaMailDecryptorTest extends TestCase
{
    private const KEY = __DIR__ . '/data/tb_mail_private_key.asc';

    private const PASSPHRASE = 'Sup3r-secret passphrase';

    #[Test]
    public function dumpsDoNotContainThePassphrase(): void
    {
        $decryptor = new TatraBankaMailDecryptor(self::KEY, self::PASSPHRASE);

        ob_start();
        var_dump($decryptor);
        $dumps = [
            'var_dump' => (string) ob_get_clean(),
            'print_r' => print_r($decryptor, true),
            'var_export' => var_export($decryptor, true),
            'array cast' => print_r((array) $decryptor, true),
        ];

        foreach ($dumps as $name => $dump) {
            $this->assertStringContainsString('tb_mail_private_key.asc', $dump, $name);
            $this->assertStringNotContainsString(self::PASSPHRASE, $dump, $name);
        }
    }

    /**
     * Decryptors serialized by 4.1.0 (a queued job, a cache) keep working, and the other way round.
     */
    #[Test]
    public function serializesLike410(): void
    {
        $serialized410 = sprintf(
            'O:63:"%1$s":2:{s:79:"%2$s%1$s%2$sprivateKeyPath";s:%3$d:"%4$s";s:75:"%2$s%1$s%2$spassphrase";s:5:"heslo";}',
            TatraBankaMailDecryptor::class,
            "\0",
            strlen(self::KEY),
            self::KEY
        );
        $encrypted = (string) file_get_contents(__DIR__ . '/data/tb_encrypted_mail_body.txt');

        $this->assertSame($serialized410, serialize(new TatraBankaMailDecryptor(self::KEY, 'heslo')));

        $decryptor = unserialize($serialized410);
        $this->assertInstanceOf(TatraBankaMailDecryptor::class, $decryptor);
        $this->assertStringContainsString('2621234415', (string) $decryptor->decrypt($encrypted));
        $this->assertStringNotContainsString('heslo', print_r($decryptor, true));
    }

    #[Test]
    public function constructorFrameRedactsThePassphrase(): void
    {
        // php.ini-production drops all arguments from traces; record them like a development setup
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            // a TypeError puts the constructor frame on the trace
            new TatraBankaMailDecryptor(123, self::PASSPHRASE); // @phpstan-ignore argument.type
            $this->fail('TypeError expected');
        } catch (\TypeError $exception) {
            $trace = $exception->getTraceAsString();
            $this->assertStringContainsString(
                'TatraBankaMailDecryptor->__construct(123, Object(SensitiveParameterValue))',
                $trace
            );
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }

    /**
     * The OpenPGP library throws "Unsupported cipher" from a method that takes the passphrase as a plain argument,
     * so no exception in the chain may record it.
     */
    #[Test]
    public function libraryExceptionTraceDoesNotContainThePassphrase(): void
    {
        $key = \OpenPGP_Message::parse((string) file_get_contents(self::KEY));
        foreach ($key as $packet) {
            if ($packet instanceof \OpenPGP_SecretKeyPacket) {
                $packet->symmetric_algorithm = 200;
            }
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'bmp-key');
        file_put_contents($path, $key->to_bytes());

        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            (new TatraBankaMailDecryptor($path, self::PASSPHRASE))->decrypt('message');
            $this->fail('An unsupported cipher must fail');
        } catch (\Exception $exception) {
            $this->assertSame('Unsupported cipher', $exception->getMessage());
            // getTraceAsString() shortens strings, so look at the recorded arguments themselves
            for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
                $this->assertNotEmpty($e->getTrace()[0]['args'] ?? null);
                foreach ($e->getTrace() as $frame) {
                    $this->assertNotContains(self::PASSPHRASE, $frame['args'] ?? [], $e->getTraceAsString());
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
            unlink($path);
        }
    }
}
