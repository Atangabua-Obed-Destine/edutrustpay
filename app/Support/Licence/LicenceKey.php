<?php

namespace App\Support\Licence;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The key every school's list is signed with. The private half is made here,
 * kept encrypted with the application key, and never shown. The public half is
 * put into EduTrust (resources/licence/), which takes no other signature.
 *
 * It is made once and never replaced from a page: every school would refuse
 * the lists made with a new one until its EduTrust was updated.
 */
final class LicenceKey
{
    private const ROW = 'licence_private_key';

    public static function exists(): bool
    {
        return DB::table('platform_settings')->where('key', self::ROW)->exists();
    }

    public static function make(): void
    {
        if (self::exists()) {
            throw new RuntimeException(__('The signing key is already there.'));
        }
        // PHP on Windows does not find its own openssl.cnf.
        $config = collect([getenv('OPENSSL_CONF') ?: null, dirname(PHP_BINARY).'/extras/ssl/openssl.cnf', 'C:/xampp/php/extras/ssl/openssl.cnf'])->first(fn ($f) => $f && is_file($f));
        $options = ['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config && PHP_OS_FAMILY === 'Windows' ? ['config' => $config] : []);
        $key = openssl_pkey_new($options);
        if (! $key || ! openssl_pkey_export($key, $pem, null, $options)) {
            throw new RuntimeException(__('This server could not make a signing key: :why', ['why' => openssl_error_string() ?: 'openssl']));
        }
        DB::table('platform_settings')->insert(['key' => self::ROW, 'value' => Crypt::encryptString($pem), 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function private(): \OpenSSLAsymmetricKey
    {
        $kept = DB::table('platform_settings')->where('key', self::ROW)->value('value') ?? throw new RuntimeException(__('Make the signing key first.'));

        return openssl_pkey_get_private(Crypt::decryptString($kept)) ?: throw new RuntimeException(__('The signing key cannot be read.'));
    }

    /** The half that goes into EduTrust. */
    public static function public(): string
    {
        return openssl_pkey_get_details(self::private())['key'];
    }
}
