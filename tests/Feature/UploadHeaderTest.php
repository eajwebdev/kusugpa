<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UploadHeaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->withoutMiddleware(\App\Http\Middleware\SystemLockMiddleware::class);
        $this->withoutMiddleware(\App\Http\Middleware\EnsureSingleSession::class);

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('summary', function (Blueprint $table) {
            $table->id();
            $table->string('crop_year');
            $table->string('week_no');
            $table->string('planter_code');
            $table->string('planter_name');
            $table->decimal('net_cane', 12, 2);
            $table->decimal('net_amount', 12, 2);
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('user_role')->nullable();
            $table->string('action');
            $table->string('module');
            $table->string('description');
            $table->text('details')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
        });

        $this->actingAs(new User(['fname' => 'Demo', 'role' => 'Administrator']));
    }

    private function uploadSummary(string $csv)
    {
        return $this->postJson(route('upload.csv', ['type' => 'summary']), [
            'crop_year' => '20232024',
            'week_no' => '1',
            'file' => UploadedFile::fake()->createWithContent('summary.csv', $csv),
        ]);
    }

    public function test_first_row_is_imported_when_the_file_has_no_header(): void
    {
        $this->uploadSummary("20232024,1,111,First Row,10,100\n20232024,1,222,Second Row,20,200\n")
            ->assertOk()->assertJsonPath('imported', 2);

        $this->assertSame(['00111', '00222'], DB::table('summary')->orderBy('id')->pluck('planter_code')->all());
    }

    /** @dataProvider headerRows */
    public function test_only_the_header_row_is_skipped(string $header): void
    {
        $this->uploadSummary("{$header}\n20232024,1,111,First Row,10,100\n20232024,1,222,Second Row,20,200\n")
            ->assertOk()->assertJsonPath('imported', 2);

        $this->assertSame(['00111', '00222'], DB::table('summary')->orderBy('id')->pluck('planter_code')->all());
    }

    public function headerRows(): array
    {
        return [
            'template header' => ['crop_year,week_no,planter_code,planter_name,net_cane,net_amount'],
            'header with BOM' => ["\xEF\xBB\xBFcrop_year,week_no,planter_code,planter_name,net_cane,net_amount"],
            'title-case header' => ['Crop Year,Week No,Planter Code,Planter Name,Net Cane,Net Amount'],
            'other wording' => ['CY,WK,CODE,NAME,CANE,AMOUNT'],
        ];
    }

    /** Planters with an Ñ were left out of the Trucking Summary, with their tons and 7.00/net ton charge */
    public function test_trucking_rows_with_enye_names_are_imported(): void
    {
        Schema::create('trucking_allowance', function (Blueprint $table) {
            $table->id();
            $table->string('crop_year');
            $table->string('week_no');
            $table->string('planter_code');
            $table->string('planter_name');
            $table->decimal('net_cane', 12, 3);
            $table->decimal('ta_amount', 12, 2);
            $table->string('trans_code');
            $table->string('user_id')->nullable();
            $table->timestamps();
        });

        // Week 7 as Excel saves it in ANSI (Ñ = \xD1), week 8 as UTF-8
        foreach (['7' => "CA\xD1ETE, VENANCIO", '8' => 'CAÑETE, VENANCIO'] as $week => $name) {
            $this->postJson(route('upload.csv', ['type' => 'trucking']), [
                'crop_year' => '20262027',
                'week_no' => (string) $week,
                'file' => UploadedFile::fake()->createWithContent('ta.csv', "20262027,{$week},59599,\"{$name}\",31.985,100,38\n"),
            ])->assertOk()->assertJsonPath('imported', 1)->assertJsonPath('errors', 0);
        }

        $this->assertSame(['CAÑETE, VENANCIO', 'CAÑETE, VENANCIO'], DB::table('trucking_allowance')->pluck('planter_name')->all());
    }

    public function test_header_only_csv_is_rejected(): void
    {
        $response = $this->postJson(route('upload.csv', ['type' => 'summary']), [
            'crop_year' => '20232024',
            'week_no' => '1',
            'file' => UploadedFile::fake()->createWithContent(
                'summary.csv',
                "crop_year,week_no,planter_code,planter_name,net_cane,net_amount\n"
            ),
        ]);

        $response->assertStatus(422)->assertJsonPath('error', 'The CSV has no data rows. Add records below the header and try again.');
        $this->assertSame(0, DB::table('summary')->count());
    }
}
