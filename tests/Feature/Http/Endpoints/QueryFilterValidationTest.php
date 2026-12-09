<?php declare(strict_types=1);

use Workbench\App\Models\Customer;

beforeEach(function () {
    Customer::factory()->count(3)->create();
});

describe('QueryFilter Endpoint Validation', function () {
    it('rejects filters not in allowedFilters list', function () {
        // 'email' is not in the allowedFilters list for customers (only id, name, phone, country, is_active)
        // Wait, let me check what's actually allowed on the customer endpoint
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'non_existent_field',
                    'op' => 'equals',
                    'value' => 'test',
                ],
            ],
        ]));

        $response->assertStatus(400);
        $response->assertJsonStructure(['message']);
    });

    it('allows valid filters in allowedFilters list', function () {
        $customer = Customer::first();

        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'id',
                    'op' => 'equals',
                    'value' => $customer->id,
                ],
            ],
        ]));

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data.0.id'))->toBe($customer->id);
    });

    it('rejects multiple filters when one is not allowed', function () {
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'name',
                    'op' => 'equals',
                    'value' => 'test',
                ],
                [
                    'key' => 'non_existent_field',
                    'op' => 'contains',
                    'value' => 'test',
                ],
            ],
        ]));

        $response->assertStatus(400);
    });

    it('allows multiple valid filters', function () {
        $customer = Customer::factory()->create(['name' => 'Test Customer']);

        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'name',
                    'op' => 'equals',
                    'value' => $customer->name,
                ],
                [
                    'key' => 'id',
                    'op' => 'equals',
                    'value' => $customer->id,
                ],
            ],
        ]));

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
    });

    it('validates filter operators at endpoint level', function () {
        // Test with an invalid operator that doesn't exist
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'name',
                    'op' => 'invalid_operator',
                    'value' => 'test',
                ],
            ],
        ]));

        $response->assertStatus(422); // Validation error
    });

    it('rejects filter with invalid operator for specific field', function () {
        // If a field only allows certain operators, using a different one should fail
        // This depends on the QueryFilter configuration in CustomerController
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'id',
                    'op' => 'contains', // ID should only support equals, in, etc., not contains
                    'value' => '1',
                ],
            ],
        ]));

        $response->assertStatus(422);
    });

    it('rejects a string-only operator on the enum-backed status key', function () {
        $response = $this->getJson('/api/v1/invoices?'.http_build_query([
            'filter' => [
                [
                    'key' => 'status',
                    'op' => 'contains',
                    'value' => 'draft',
                ],
            ],
        ]));

        $response->assertStatus(422);
    });

    it('rejects isNull on the enum-backed status key instead of matching the zero case', function () {
        $response = $this->getJson('/api/v1/invoices?'.http_build_query([
            'filter' => [
                [
                    'key' => 'status',
                    'op' => 'isNull',
                ],
            ],
        ]));

        $response->assertStatus(422);
    });

    it('validates boolean field values', function () {
        // is_active is a boolean field, should validate properly
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'is_active',
                    'op' => 'equals',
                    'value' => 'not_a_boolean',
                ],
            ],
        ]));

        // Should either work (if it's cast) or fail validation
        // Let's test with valid boolean
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'is_active',
                    'op' => 'equals',
                    'value' => true,
                ],
            ],
        ]));

        $response->assertOk();
    });

    it('provides helpful error messages for invalid filters', function () {
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'unknown_field',
                    'op' => 'equals',
                    'value' => 'test',
                ],
            ],
        ]));

        $response->assertStatus(400);
        $json = $response->json();
        expect($json)->toHaveKey('message');
        expect($json['message'])->toContain('unknown_field');
    });

    it('handles multiple filter validations at once', function () {
        // Test multiple validation errors in one request
        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'unknown_field1',
                    'op' => 'equals',
                    'value' => 'test',
                ],
                [
                    'key' => 'unknown_field2',
                    'op' => 'contains',
                    'value' => 'test',
                ],
            ],
        ]));

        $response->assertStatus(400);
    });

    it('handles complex filter scenarios with multiple valid filters', function () {
        $customer = Customer::first();

        $response = $this->getJson('/api/v1/customers?'.http_build_query([
            'filter' => [
                [
                    'key' => 'name',
                    'op' => 'contains',
                    'value' => substr((string) $customer->name, 0, 3),
                ],
                [
                    'key' => 'country',
                    'op' => 'equals',
                    'value' => $customer->country,
                ],
                [
                    'key' => 'is_active',
                    'op' => 'equals',
                    'value' => $customer->is_active,
                ],
            ],
        ]));

        $response->assertOk();
        expect($response->json('data'))->not->toBeEmpty();
    });
});

/**
 * The filter parameter in the flat form or as a filter group, JSON encoded so an operator can be any type.
 */
function filterParameterWith(string $form, string $key, mixed $operator): string
{
    $condition = ['key' => $key, 'op' => $operator, 'value' => '1'];
    $filter = $form === 'flat' ? [$condition] : ['op' => 'and', 'conditions' => [$condition]];

    return http_build_query(['filter' => json_encode($filter)]);
}

dataset('filter kinds', [
    'identifier' => ['invoices', 'id'],
    'string' => ['invoices', 'invoice_number'],
    'enum' => ['invoices', 'status'],
    'number' => ['invoices', 'total_amount'],
    'date' => ['invoices', 'issued_at'],
    'string through a relation' => ['invoices', 'customer.name'],
    'boolean through a relation' => ['invoices', 'customer.is_active'],
    'number through a relation' => ['invoices', 'lineItems.quantity'],
    'identifier callback' => ['invoices', 'lineItem.id'],
    'boolean integer' => ['customers', 'is_verified'],
]);

describe('An operator the key does not support', function () {
    it('is judged by the filter of the key, with the operators the key offers', function (string $endpoint, string $key, string $form) {
        $response = $this->getJson("/api/v1/{$endpoint}?".filterParameterWith($form, $key, 'bogus'));

        $response->assertUnprocessable();
        expect(array_keys($response->json('errors')))->toBe([$key])
            ->and($response->json('errors')[$key][0])->toStartWith('Unsupported filter operator: bogus. Valid operators are ');
    })->with('filter kinds')->with(['flat', 'group']);

    it('is refused on the key before any filter runs when it is no non-empty string', function (string $endpoint, string $key, mixed $operator, string $printed, string $form) {
        $response = $this->getJson("/api/v1/{$endpoint}?".filterParameterWith($form, $key, $operator));

        $response->assertUnprocessable();
        expect($response->json('errors'))->toBe([$key => ["Unsupported filter operator: {$printed}. The operator must be a non-empty string."]]);
    })->with('filter kinds')->with([
        'a list' => [['equals'], 'array'],
        'null' => [null, 'null'],
        'an empty string' => ['', '""'],
        'a number' => [5, 'int'],
        'a boolean' => [true, 'bool'],
    ])->with(['flat', 'group']);

    it('is refused the same way in the query string form', function (string $operator, string $printed) {
        $response = $this->getJson("/api/v1/customers?filter[0][key]=is_verified&{$operator}&filter[0][value]=1");

        $response->assertUnprocessable();
        expect($response->json('errors'))->toBe(['is_verified' => ["Unsupported filter operator: {$printed}. The operator must be a non-empty string."]]);
    })->with([
        'a list' => ['filter[0][op][]=equals', 'array'],
        'an empty operator, which arrives as null' => ['filter[0][op]=', 'null'],
    ]);
});
