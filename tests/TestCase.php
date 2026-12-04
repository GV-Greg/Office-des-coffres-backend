<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Paire de clés Passport des tests, fabriquée une fois par processus : aucune clé privée n'est
     * versionnée, et les tests ne dépendent pas des clés présentes sur la machine.
     *
     * @var array{private: string, public: string}|null
     */
    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$passportKeys ??= self::generatePassportKeys();

        config([
            'passport.private_key' => self::$passportKeys['private'],
            'passport.public_key' => self::$passportKeys['public'],
        ]);
    }

    /**
     * @return array{private: string, public: string}
     */
    private static function generatePassportKeys(): array
    {
        $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pair, $private);

        return ['private' => $private, 'public' => openssl_pkey_get_details($pair)['key']];
    }
}
