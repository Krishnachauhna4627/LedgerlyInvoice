<?php

namespace App\Libraries;

use Config\Payu;

/**
 * PayU hashes (SHA-512 with the merchant salt). The request hash proves the form came from us; the response
 * hash proves a callback came from PayU, so a callback with a wrong hash changes nothing.
 * https://docs.payu.in/docs/generate-hash-merchant-hosted
 */
class PayuGateway
{
    public const NAME = 'payu';

    /** Fields of the hash, in order (udf1…udf5 are always sent, empty). */
    private const UDFS = ['udf1', 'udf2', 'udf3', 'udf4', 'udf5'];

    public function __construct(private readonly Payu $config)
    {
    }

    /**
     * The form fields to post to PayU, hash included.
     *
     * @param array{txnid: string, amount: string, productinfo: string, firstname: string, email: string, phone: string, surl: string, furl: string} $fields
     *
     * @return array<string, string>
     */
    public function formFields(array $fields): array
    {
        $fields = ['key' => $this->config->key] + $fields + array_fill_keys(self::UDFS, '');
        // key|txnid|amount|productinfo|firstname|email|udf1|udf2|udf3|udf4|udf5||||||SALT
        $parts = [
            $fields['key'], $fields['txnid'], $fields['amount'], $fields['productinfo'], $fields['firstname'], $fields['email'],
            ...array_map(static fn (string $udf): string => $fields[$udf], self::UDFS),
            '', '', '', '', '', $this->config->salt,
        ];
        $fields['hash'] = hash('sha512', implode('|', $parts));

        return $fields;
    }

    /**
     * Whether a callback's hash is right for its fields (and it is for our merchant key).
     *
     * @param array<string, mixed> $post
     */
    public function verifyResponse(array $post): bool
    {
        $get = static fn (string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
        if ($get('hash') === '' || ! hash_equals($this->config->key, $get('key'))) {
            return false;
        }
        // [additional_charges|]SALT|status||||||udf5|udf4|udf3|udf2|udf1|email|firstname|productinfo|amount|txnid|key
        $parts = [
            $this->config->salt, $get('status'), '', '', '', '', '',
            ...array_map($get, array_reverse(self::UDFS)),
            $get('email'), $get('firstname'), $get('productinfo'), $get('amount'), $get('txnid'), $get('key'),
        ];
        if ($get('additional_charges') !== '') {
            array_unshift($parts, $get('additional_charges'));
        }

        return hash_equals(hash('sha512', implode('|', $parts)), strtolower($get('hash')));
    }

    public function paymentUrl(): string
    {
        return $this->config->paymentUrl();
    }
}
