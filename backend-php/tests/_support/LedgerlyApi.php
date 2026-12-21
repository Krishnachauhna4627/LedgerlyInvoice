<?php

namespace Tests\Support;

use App\Exceptions\HttpError;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * API helpers for feature tests on LedgerlyDatabaseTestCase: signs up one company with full access
 * (state set, free month started) and calls the API as its owner.
 */
trait LedgerlyApi
{
    use FeatureTestTrait;

    private string $token;

    protected function signUpWithFullAccess(): void
    {
        $signup = $this->api('post', 'api/auth/signup', [
            'name'     => 'Test Owner',
            'username' => 'test_owner',
            'email'    => 'owner@example.com',
            'phone'    => '9876543210',
            'company'  => 'Test Co',
            'password' => 'Str0ng!Passw0rd',
        ], false);
        $signup->assertStatus(201);
        $this->token = $this->json($signup)['token'];

        // Invoices need the business state; purchases, payments and the ledger need full access (the free month).
        $this->testDb->table('companies')->update(['state_code' => '03']);
        $this->api('post', 'api/subscription/free')->assertStatus(201);
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function api(string $method, string $path, array $body = [], bool $auth = true): TestResponse
    {
        // withHeaders() replaces the headers of every later call, so set them each time.
        return $this->withBodyFormat('json')
            ->withHeaders($auth ? ['Authorization' => 'Bearer ' . $this->token] : [])
            ->call($method, $path, $body);
    }

    /**
     * Sends $raw as the request body exactly as given (e.g. not a JSON object).
     */
    protected function apiRaw(string $method, string $path, string $raw): TestResponse
    {
        return $this->withBodyFormat('')
            ->withBody($raw)
            ->withHeaders(['Authorization' => 'Bearer ' . $this->token, 'Content-Type' => 'application/json'])
            ->call($method, $path);
    }

    /**
     * Feature tests get the HttpError itself (the JSON exception handler only runs in a real request).
     * Any other exception (e.g. a PHP error that would be a 500) fails the test.
     *
     * @param array<string, string>|null $fieldErrors the field errors that must be present
     */
    protected function assertApiError(int $status, string $message, callable $call, ?array $fieldErrors = null): void
    {
        try {
            $call();
        } catch (HttpError $e) {
            $this->assertSame($status, $e->status);
            $this->assertSame($message, $e->getMessage());
            foreach ($fieldErrors ?? [] as $field => $error) {
                $this->assertSame($error, $e->errors[$field] ?? null, "field error for {$field}");
            }

            return;
        }
        $this->fail("Expected HTTP {$status}");
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(TestResponse $response): array
    {
        return json_decode($response->getJSON(), true);
    }

    /**
     * @return int the new party's id
     */
    protected function createParty(string $name = 'Both Ways Traders'): int
    {
        $res = $this->api('post', 'api/clients', [
            'name' => $name, 'stateCode' => '03', 'address' => null, 'gstin' => null,
            'phone' => null, 'email' => null, 'openingBalance' => 0,
        ]);
        $res->assertStatus(201);

        return $this->json($res)['id'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function line(float $price): array
    {
        return ['itemId' => null, 'description' => 'Goods', 'narration' => null, 'hsnSac' => null,
            'quantity' => 1, 'unit' => null, 'unitPrice' => $price, 'gstRate' => 0];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected function invoiceBody(int $party, array $overrides = []): array
    {
        return [
            'clientId' => $party, 'invoiceNumber' => 'INV-1', 'invoiceDate' => '2026-12-01', 'dueDate' => null,
            'placeOfSupplyCode' => null, 'transportDetails' => null, 'reverseCharge' => false,
            'template' => 'classic', 'status' => 'unpaid', 'lines' => [$this->line(100)], ...$overrides,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected function receiptBody(int $party, array $overrides = []): array
    {
        return [
            'clientId' => $party, 'receiptNumber' => 'RCT-1', 'receiptDate' => '2026-12-02', 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => 100, 'reference' => null, ...$overrides,
        ];
    }
}
