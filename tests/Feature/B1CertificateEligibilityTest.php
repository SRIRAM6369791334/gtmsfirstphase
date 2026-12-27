<?php

namespace Tests\Feature;

use App\Models\EnvironmentProject;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

class B1CertificateEligibilityTest extends TestCase
{
    public function test_b1_and_b2_require_final_ppt_approval_before_certificate_issuance(): void
    {
        config(['database.default' => 'isolated', 'database.connections.isolated' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::statement('CREATE TABLE environment_projects (id INTEGER PRIMARY KEY, category TEXT, status TEXT, b1_stage TEXT, ppt_stage_1_id INTEGER)');
        DB::statement('CREATE TABLE ppt_applications (id INTEGER PRIMARY KEY, environment_project_id INTEGER, status TEXT, deleted_at TEXT, branch_id INTEGER)');
        foreach (['sc1_prep', 'sc1_ppt_review', 'sc2_prep', 'sc2_ppt_review', 'completed', null] as $stage) {
            DB::table('environment_projects')->insert(['category' => 'B1', 'status' => 'approved', 'b1_stage' => $stage]);
        }
        DB::table('environment_projects')->insert([
            ['category' => 'B1', 'status' => 'draft', 'b1_stage' => 'completed'],
            ['category' => 'B2', 'status' => 'approved', 'b1_stage' => null],
            ['category' => 'B2', 'status' => 'validation', 'b1_stage' => null],
        ]);

        $eligible = fn () => EnvironmentProject::withoutGlobalScopes()->approvedForEcCertificate()->orderBy('id')->pluck('id')->all();
        $this->assertSame([5], $eligible());
        DB::table('environment_projects')->where('id', 8)->update(['ppt_stage_1_id' => 1]);
        DB::table('ppt_applications')->insert(['id' => 1, 'environment_project_id' => 8, 'status' => 'validation']);
        $this->assertSame([5], $eligible());
        DB::table('ppt_applications')->update(['status' => 'approved']);
        $this->assertSame([5, 8], $eligible());
        DB::table('ppt_applications')->update(['environment_project_id' => 9]);
        $this->assertSame([5], $eligible());
    }
}
