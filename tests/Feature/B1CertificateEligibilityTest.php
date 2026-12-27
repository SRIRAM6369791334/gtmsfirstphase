<?php

namespace Tests\Feature;

use App\Models\EnvironmentProject;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

class B1CertificateEligibilityTest extends TestCase
{
    public function test_b1_needs_final_ppt_approval_before_certificate_issuance(): void
    {
        config(['database.default' => 'isolated', 'database.connections.isolated' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::statement('CREATE TABLE environment_projects (id INTEGER PRIMARY KEY, category TEXT, status TEXT, b1_stage TEXT)');
        foreach (['sc1_prep', 'sc1_ppt_review', 'sc2_prep', 'sc2_ppt_review', 'completed', null] as $stage) {
            DB::table('environment_projects')->insert(['category' => 'B1', 'status' => 'approved', 'b1_stage' => $stage]);
        }
        DB::table('environment_projects')->insert([
            ['category' => 'B1', 'status' => 'draft', 'b1_stage' => 'completed'],
            ['category' => 'B2', 'status' => 'approved', 'b1_stage' => null],
            ['category' => 'B2', 'status' => 'validation', 'b1_stage' => null],
        ]);

        $this->assertSame([5, 8], EnvironmentProject::withoutGlobalScopes()
            ->approvedForEcCertificate()->orderBy('id')->pluck('id')->all());
    }
}
