<?php
declare(strict_types=1);

namespace Tomaj\BankMailsParser\Parser\TatraBanka;

class TatraBankaMailDecryptor
{
    private string $privateKeyPath;

    /** @var \SensitiveParameterValue<string> */
    private \SensitiveParameterValue $passphrase;

    public function __construct(
        string $privateKeyPath,
        #[\SensitiveParameter]
        string $passphrase
    ) {
        $this->privateKeyPath = $privateKeyPath;
        $this->passphrase = new \SensitiveParameterValue($passphrase);
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0" . self::class . "\0passphrase"] = $this->passphrase->getValue();

        return $data;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        $privateKeyPath = $data["\0" . self::class . "\0privateKeyPath"] ?? null;
        $passphrase = $data["\0" . self::class . "\0passphrase"] ?? null;
        if (!is_string($privateKeyPath) || !is_string($passphrase)) {
            throw new \InvalidArgumentException('Invalid serialized ' . self::class);
        }

        $this->privateKeyPath = $privateKeyPath;
        $this->passphrase = new \SensitiveParameterValue($passphrase);
    }

    public function decrypt(string $contents): ?string
    {
        if (!$this->privateKeyPath || !file_exists($this->privateKeyPath)) {
            throw new \Exception('missing path to TatraBanka PGP private key in config');
        }

        $privateKey = \OpenPGP_Message::parse(file_get_contents($this->privateKeyPath));
        foreach ($privateKey as $p) {
            if (!($p instanceof \OpenPGP_SecretKeyPacket || $p instanceof \OpenPGP_SecretSubkeyPacket)) {
                continue;
            }

            $privateKey = $this->decryptSecretKey($p);
        }

        $msg = \OpenPGP_Message::parse(\OpenPGP::unarmor($contents, 'PGP MESSAGE'));

        $decryptor = new \OpenPGP_Crypt_RSA($privateKey);
        $decrypted = $decryptor->decrypt($msg);

        if ($decrypted) {
            return $decrypted->packets[0]->data;
        }

        return null;
    }

    private function decryptSecretKey(mixed $packet): mixed
    {
        try {
            return \OpenPGP_Crypt_Symmetric::decryptSecretKey($this->passphrase->getValue(), $packet);
        } catch (\Throwable $exception) {
            // without previous: the library exception's trace is the one that holds the passphrase
            throw new \Exception($exception->getMessage());
        }
    }
}
