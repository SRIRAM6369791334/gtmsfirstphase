<?php

namespace Tests\Feature;

use App\Models\AdvanceInvoice;
use App\Models\User;
use App\Services\ApplicationCollections;
use App\Services\AutoInvoice;
use App\Services\InvoiceNumbering;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdvanceInvoiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'isolated', 'database.connections.isolated'=>[
            'driver'=>'sqlite', 'database'=>':memory:',
        ]]);
        $this->withoutMiddleware();
        $user = new class extends User {
            public function canAny($abilities, $arguments = []) { return true; }
        };
        $user->id = 9;
        $this->actingAs($user);
        foreach (ApplicationCollections::modules() as [$class, , $number]) {
            $table = (new $class)->getTable();
            DB::statement("CREATE TABLE $table (id INTEGER PRIMARY KEY, $number TEXT, customer_id INTEGER, status TEXT, survey_status TEXT, payment_status TEXT, paid_amount REAL, deleted_at TEXT)");
            DB::table($table)->insert(['id'=>1,$number=>'TEST-1','customer_id'=>1,'payment_status'=>'partial','paid_amount'=>25000]);
        }
        (require database_path('migrations/2026_12_27_120000_add_advance_invoices.php'))->up();
        DB::statement('CREATE TABLE customers (id INTEGER PRIMARY KEY, customer_name TEXT, company_name TEXT, mobile_num TEXT, address TEXT, area TEXT, gstin TEXT, district_id INTEGER, deleted_at TEXT)');
        DB::table('customers')->insert(['id'=>1,'customer_name'=>'Demo client']);
        DB::statement('CREATE TABLE bank_accounts (id INTEGER PRIMARY KEY, is_default INTEGER, is_active INTEGER)');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE application_gst (application_type TEXT, application_id INTEGER, sgst_rate REAL, cgst_rate REAL)');
        DB::statement('CREATE TABLE application_trash_events (in_trash INTEGER, record_id INTEGER, module TEXT)');
        DB::statement('CREATE TABLE payment_receipts (id INTEGER PRIMARY KEY, receipt_number TEXT, customer_id INTEGER, application_type TEXT, application_id INTEGER, amount_paid REAL, gst_amount REAL DEFAULT 0, balance_due REAL, previous_paid REAL, payment_mode TEXT, bank_account_id INTEGER, transaction_date TEXT, notes TEXT, branch_id INTEGER, created_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
    }

    public function test_independent_invoices_and_taxbill_print(): void
    {
        $this->withoutExceptionHandling();
        foreach (ApplicationCollections::modules() as $type => [$class]) {
            $base = "/advance/$type/1";
            $payload = ['submission_token'=>(string) Str::uuid(), 'invoice_date'=>'2026-01-01',
                'consignee_name'=>'Example client', 'gst_mode'=>'inclusive','gst_rate'=>18,
                'items'=>[['description_bullets'=>'Test service','qty'=>2,'amount'=>25000]]];
            $this->post($base, $payload)->assertRedirect();
            $this->post($base, $payload)->assertRedirect();
            $row = AdvanceInvoice::whereModule($type)->sole();
            $this->assertEquals(25000, $row->grand_total);
            $this->assertEquals(21186.44, $row->details['subtotal']);
            $this->get("$base/$row->id/print")->assertOk()->assertSee('ADVANCE INVOICE')
                ->assertSee('Test service')->assertDontSee('Pending Amount')->assertDontSee('Product Value');
            unset($payload['submission_token']);
            $payload['gst_mode'] = 'exclusive';
            $this->put("$base/$row->id", $payload)->assertRedirect();
            $this->assertEquals(29500, $row->fresh()->grand_total);
            $this->assertEquals(25000, $class::find(1)->paid_amount);
        }
        $this->assertDatabaseCount('advance_invoices',8);
        $this->assertDatabaseCount('payment_receipts',0);
    }

    public function test_form_and_history(): void
    {
        $this->withoutExceptionHandling();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $layout = new \Illuminate\Filesystem\Filesystem();
        $path = sys_get_temp_dir().'/advance-'.Str::uuid();
        $layout->makeDirectory($path.'/layouts', 0755, true);
        try {
            $layout->put($path.'/layouts/app.blade.php', "@yield('main_content') @stack('scripts')");
            view()->getFinder()->prependLocation($path);
            $this->get('/advance/lease/1/create')->assertOk()->assertSee('Demo client')->assertSee('25000');
            foreach (ApplicationCollections::modules() as $type => [$class]) {
                $panel = view('advance.panel', ['advanceModule'=>$type,'advanceRecord'=>$class::find(1),'paymentPanel'=>true])->render();
                $this->assertStringContainsString('payment_transaction_date',$panel);
                $this->assertStringContainsString('Create Advance Invoice',$panel);
            }
            $this->post('/advance/lease/1', ['submission_token'=>(string) Str::uuid(), 'invoice_date'=>'2026-01-01',
                'consignee_name'=>'Example client','gst_mode'=>'off','gst_rate'=>0,
                'items'=>[['description_bullets'=>'Sample service','qty'=>1,'amount'=>50]]])->assertRedirect();
            $this->get('/advance/lease/1')->assertOk()->assertSee('ADV-');
            $this->get('/advance/lease/1/1/edit')->assertOk()->assertSee('Sample service');
            $this->delete('/advance/lease/1/1')->assertRedirect();
            $this->assertDatabaseCount('advance_invoices',0);
        } finally {
            $layout->deleteDirectory($path);
        }
    }

    public function test_paid_cap_is_per_invoice(): void
    {
        $data = ['invoice_date'=>'2026-01-01','consignee_name'=>'Demo client','gst_mode'=>'off','gst_rate'=>18,
            'items'=>[['description_bullets'=>'Service fee','qty'=>1,'amount'=>25000]]];
        foreach ([1,2] as $i) {
            $this->postJson('/advance/lease/1', $data+['submission_token'=>(string) Str::uuid()])->assertRedirect();
        }
        $data['items'][0]['amount'] = 25000.01;
        $this->postJson('/advance/lease/1', $data+['submission_token'=>(string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('advance_invoices',2);
    }

    public function test_unpaid_and_cross_module_requests_are_blocked(): void
    {
        $payload = ['invoice_date'=>'2026-01-01','consignee_name'=>'Demo client','gst_mode'=>'off','gst_rate'=>0,
            'items'=>[['description_bullets'=>'Service fee','qty'=>1,'amount'=>1]]];
        $this->postJson('/advance/lease/1', $payload+['submission_token'=>(string) Str::uuid()])->assertRedirect();
        $this->get('/advance/ppt/1/1/print')->assertNotFound();
        $this->putJson('/advance/mining/1/1', $payload)->assertNotFound();
        foreach (['free','pending'] as $status) {
            DB::table('lease_applications')->update(['paid_amount'=>0,'payment_status'=>$status]);
            $this->postJson('/advance/lease/1', $payload+['submission_token'=>(string) Str::uuid()])->assertUnprocessable();
        }
        $this->assertDatabaseCount('advance_invoices',1);
    }

    public function test_selected_date_reaches_auto_receipt_for_every_module(): void
    {
        $this->mock(InvoiceNumbering::class)->shouldReceive('forReceipt')->times(8)->andReturn([]);
        foreach (ApplicationCollections::modules() as $type => [$class]) {
            $record = $class::findOrFail(1);
            $record->fill(['payment_transaction_date'=>'2025-02-03']);
            $record->product_value = 30000;
            $record->pending_amount = 5000;
            $record->branch_id = 1;
            $this->assertTrue(AutoInvoice::receiptWhatIsPaid($record, $type));
            $this->assertSame('2025-02-03', \App\Models\PaymentReceipt::where('application_type', $type)->sole()->transaction_date->toDateString());
        }
    }
}
