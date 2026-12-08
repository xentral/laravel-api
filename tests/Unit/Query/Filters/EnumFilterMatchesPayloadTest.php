<?php declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Workbench\App\Enums\TestContactChannelEnum;
use Workbench\App\Enums\TestStatusEnum;
use Workbench\App\Enums\TestTaxationEnum;
use Workbench\App\Models\Customer;
use Workbench\App\Models\Invoice;
use Xentral\LaravelApi\Query\Filters\FilterOperator;
use Xentral\LaravelApi\Query\Filters\QueryFilter;

/**
 * An enum key matches the rows whose payload shows the filtered value: every stored code the mapping
 * reads as that value, and for the default also NULL and every code the mapping lacks. Without a
 * default those rows read as null.
 */
const CONTACT_ROWS = [
    'email' => 'email',
    'telefon' => 'telefon',
    'anruf' => 'anruf',
    'brief' => 'brief',
    'empty' => '',
    'null' => null,
    'fax' => 'fax',
];

/**
 * @param  array<string, mixed>  $filter
 * @return list<string> the labels of CONTACT_ROWS the filter keeps, in their order
 */
function contactsMatching(array $filter, ?TestContactChannelEnum $default = null): array
{
    $ids = array_map(
        fn (?string $code) => Customer::factory()->create(['preferred_contact' => $code])->id,
        CONTACT_ROWS,
    );

    $query = Customer::query();
    $operators = [...FilterOperator::ENUM, FilterOperator::IS_NULL, FilterOperator::IS_NOT_NULL];
    $enumFilter = QueryFilter::enum('preferredContact', TestContactChannelEnum::class, 'preferred_contact', $operators, default: $default);
    $enumFilter->getFilterClass()($query, $filter, 'preferred_contact');

    return array_keys(array_intersect($ids, $query->pluck('id')->all()));
}

describe('An enum key without a default', function () {
    it('matches the rows whose payload shows the value', function (array $filter, array $expected) {
        expect(contactsMatching($filter))->toBe($expected);
    })->with([
        'equals a value stored under two codes' => [['operator' => 'equals', 'value' => 'phone'], ['telefon', 'anruf']],
        'notEquals a value stored under two codes' => [['operator' => 'notEquals', 'value' => 'phone'], ['email', 'brief', 'empty', 'null', 'fax']],
        'in' => [['operator' => 'in', 'value' => ['phone', 'letter']], ['telefon', 'anruf', 'brief']],
        'notIn' => [['operator' => 'notIn', 'value' => ['phone', 'letter']], ['email', 'empty', 'null', 'fax']],
        'isNull reads unknown codes as null' => [['operator' => 'isNull'], ['empty', 'null', 'fax']],
        'isNotNull leaves unknown codes out' => [['operator' => 'isNotNull'], ['email', 'telefon', 'anruf', 'brief']],
        'equals without a value' => [['operator' => 'equals', 'value' => null], []],
        'notEquals without a value' => [['operator' => 'notEquals', 'value' => null], array_keys(CONTACT_ROWS)],
    ]);

    it('binds integer codes as strings, so MySQL compares a text column as text and not "" as 0', function (array $filter, array $bindings) {
        $query = Customer::query();
        QueryFilter::enum('taxType', TestTaxationEnum::class, 'preferred_contact', [...FilterOperator::ENUM, FilterOperator::IS_NULL])
            ->getFilterClass()($query, $filter, 'preferred_contact');

        expect($query->getBindings())->toBe($bindings);
    })->with([
        'equals' => [['operator' => 'equals', 'value' => 'domestic'], ['0']],
        'isNull' => [['operator' => 'isNull'], ['0', '1', '2']],
    ]);
});

describe('An enum key with a default', function () {
    it('reads NULL, the empty string and unknown codes as the default', function (array $filter, array $expected) {
        expect(contactsMatching($filter, TestContactChannelEnum::Email))->toBe($expected);
    })->with([
        'equals the default' => [['operator' => 'equals', 'value' => 'email'], ['email', 'empty', 'null', 'fax']],
        'notEquals the default' => [['operator' => 'notEquals', 'value' => 'email'], ['telefon', 'anruf', 'brief']],
        'in with the default' => [['operator' => 'in', 'value' => ['email', 'letter']], ['email', 'brief', 'empty', 'null', 'fax']],
        'notIn with the default' => [['operator' => 'notIn', 'value' => ['email', 'letter']], ['telefon', 'anruf']],
        'equals another value' => [['operator' => 'equals', 'value' => 'phone'], ['telefon', 'anruf']],
        'notEquals another value' => [['operator' => 'notEquals', 'value' => 'phone'], ['email', 'brief', 'empty', 'null', 'fax']],
        'in every value' => [['operator' => 'in', 'value' => ['email', 'phone', 'letter']], array_keys(CONTACT_ROWS)],
        'notIn every value' => [['operator' => 'notIn', 'value' => ['email', 'phone', 'letter']], []],
        'isNull' => [['operator' => 'isNull'], []],
        'isNotNull' => [['operator' => 'isNotNull'], array_keys(CONTACT_ROWS)],
    ]);

    it('reads a related row the same way', function (string $operator, array $expected) {
        $invoices = collect(['telefon' => 'telefon', 'email' => 'email', 'null' => null])
            ->map(fn (?string $code) => Invoice::factory()
                ->for(Customer::factory()->state(['preferred_contact' => $code]))
                ->create()
                ->id);

        $query = Invoice::query();
        QueryFilter::enum('customer.preferredContact', TestContactChannelEnum::class, 'customer.preferred_contact', default: TestContactChannelEnum::Email)
            ->getFilterClass()($query, ['operator' => $operator, 'value' => 'email'], 'customer.preferred_contact');

        expect($query->pluck('id')->sort()->values()->all())->toBe($invoices->only($expected)->sort()->values()->all());
    })->with([
        'equals the default' => ['equals', ['email', 'null']],
        'notEquals the default' => ['notEquals', ['telefon']],
    ]);

    it('rejects a default that is not a case of the enum', function () {
        QueryFilter::enum('status', TestStatusEnum::class, default: TestContactChannelEnum::Email);
    })->throws(InvalidArgumentException::class);
});

it('rejects a nested list as value on the public filter name', function () {
    try {
        contactsMatching(['operator' => 'in', 'value' => [['phone']]]);
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['preferredContact']);

        return;
    }

    $this->fail('A nested list was accepted as a value.');
});
