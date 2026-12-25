<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->token = auth('api')->login($this->user);
    }

    private function importCsv(string $csv): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
        ])->post('/api/customers/import', [
            'file' => UploadedFile::fake()->createWithContent('customers.csv', $csv),
        ]);
    }

    public function test_imports_customers_from_a_csv_file(): void
    {
        $response = $this->importCsv(implode("\n", [
            'name,email,phone,external_id,status',
            'Jane Roe,jane.roe@example.com,+15550100,CRM-1,active',
            'John Doe,john.doe@example.com,+15550101,CRM-2,inactive',
            '',
        ]));

        $response->assertOk()
            ->assertJsonPath('message', 'Import completed. 2 customers imported.')
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.total_errors', 0)
            ->assertJsonPath('data.errors', []);

        $this->assertDatabaseHas('customers', [
            'user_id' => $this->user->id,
            'name' => 'Jane Roe',
            'email' => 'jane.roe@example.com',
            'phone' => '+15550100',
            'external_id' => 'CRM-1',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('customers', [
            'user_id' => $this->user->id,
            'email' => 'john.doe@example.com',
            'status' => 'inactive',
        ]);
        $this->assertSame(2, Customer::query()->where('user_id', $this->user->id)->count());
    }

    public function test_optional_columns_may_be_omitted(): void
    {
        $response = $this->importCsv("name,email\nJane Roe,jane.roe@example.com\n");

        $response->assertOk()
            ->assertJsonPath('data.imported', 1);

        $customer = Customer::query()->where('email', 'jane.roe@example.com')->sole();
        $this->assertSame($this->user->id, $customer->user_id);
        $this->assertSame('active', $customer->status);
        $this->assertNull($customer->phone);
        $this->assertNull($customer->external_id);
    }

    public function test_invalid_rows_are_reported_and_valid_rows_are_still_imported(): void
    {
        $response = $this->importCsv(implode("\n", [
            'name,email',
            'Jane Roe,jane.roe@example.com',
            ',missing.name@example.com',
            'No Email,not-an-email',
            '',
        ]));

        $response->assertOk()
            ->assertJsonPath('message', 'Import completed. 1 customers imported.')
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.total_errors', 2)
            ->assertJsonCount(2, 'data.errors')
            ->assertJsonPath('data.errors.0.error', 'Name is required')
            ->assertJsonPath('data.errors.1.error', 'Valid email is required');

        $this->assertSame(
            ['jane.roe@example.com'],
            Customer::query()->where('user_id', $this->user->id)->pluck('email')->all()
        );
    }

    public function test_errors_report_the_line_of_the_file_the_row_is_on(): void
    {
        $response = $this->importCsv(implode("\n", [
            'name,email',
            ',missing.name@example.com',
            'Jane Roe,jane.roe@example.com',
            'No Email,not-an-email',
            'John Doe,john.doe@example.com',
            ',also.missing.name@example.com',
            '',
        ]));

        $response->assertOk()
            ->assertJsonPath('data.imported', 2)
            ->assertExactJson([
                'message' => 'Import completed. 2 customers imported.',
                'data' => [
                    'imported' => 2,
                    'errors' => [
                        ['row' => 2, 'error' => 'Name is required'],
                        ['row' => 4, 'error' => 'Valid email is required'],
                        ['row' => 6, 'error' => 'Name is required'],
                    ],
                    'total_errors' => 3,
                ],
            ]);
    }

    public function test_error_line_numbers_count_blank_lines_in_the_file(): void
    {
        $response = $this->importCsv(implode("\n", [
            'name,email',
            'Jane Roe,jane.roe@example.com',
            '',
            'No Email,not-an-email',
            '',
        ]));

        $response->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.errors', [['row' => 4, 'error' => 'Valid email is required']]);
    }

    public function test_existing_customer_with_the_same_email_is_updated(): void
    {
        $existing = Customer::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Old Name',
            'email' => 'jane.roe@example.com',
            'status' => 'inactive',
        ]);

        $response = $this->importCsv("name,email,status\nJane Roe,jane.roe@example.com,active\n");

        $response->assertOk()
            ->assertJsonPath('data.imported', 1);

        $this->assertSame(1, Customer::query()->where('user_id', $this->user->id)->count());

        $existing->refresh();
        $this->assertSame('Jane Roe', $existing->name);
        $this->assertSame('active', $existing->status);
    }

    public function test_import_never_touches_another_owners_customer(): void
    {
        $foreign = Customer::factory()->create([
            'name' => 'Foreign Customer',
            'email' => 'shared@example.com',
            'status' => 'blocked',
        ]);

        $response = $this->importCsv("name,email,status\nImported Customer,shared@example.com,active\n");

        $response->assertOk()
            ->assertJsonPath('data.imported', 1);

        $foreign->refresh();
        $this->assertSame('Foreign Customer', $foreign->name);
        $this->assertSame('blocked', $foreign->status);

        $own = Customer::query()->where('user_id', $this->user->id)->sole();
        $this->assertSame('Imported Customer', $own->name);
        $this->assertSame('shared@example.com', $own->email);
    }

    public function test_import_requires_a_file(): void
    {
        $response = $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/customers/import', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_import_rejects_files_that_are_not_csv_or_text(): void
    {
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
        ])->post('/api/customers/import', [
            'file' => UploadedFile::fake()->create('customers.pdf', 12, 'application/pdf'),
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_import_requires_authentication(): void
    {
        $response = $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/customers/import', [
                'file' => UploadedFile::fake()->createWithContent('customers.csv', "name,email\nJane Roe,jane.roe@example.com\n"),
            ]);

        $response->assertStatus(401);
        $this->assertSame(0, Customer::query()->count());
    }
}
