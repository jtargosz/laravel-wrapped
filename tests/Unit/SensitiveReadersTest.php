<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\Issue;
use Jtargosz\Wrapped\Sensitive\ModelReader;
use Jtargosz\Wrapped\Sensitive\SchemaReader;
use Jtargosz\Wrapped\Sensitive\SensitiveFields;
use Jtargosz\Wrapped\Sensitive\SensitiveLogging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SensitiveReadersTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function columns(): array
    {
        return [
            'diagnosis' => ['diagnosis', 'health'],
            'prefixed' => ['patient_diagnosis', 'health'],
            'camel case' => ['bloodType', 'health'],
            'polish health' => ['rozpoznanie', 'health'],
            'polish medicine' => ['lek_nazwa', 'health'],
            'pesel' => ['pesel', 'identifier'],
            'upper case' => ['IBAN', 'financial'],
            'card number' => ['card_number', 'financial'],
            'national id ends in id' => ['national_id', 'identifier'],
            'fingerprint' => ['fingerprint', 'biometric'],
            'policy url' => ['allergy_policy_url', null],
            'count' => ['diagnosis_count', null],
            'foreign key' => ['diagnosis_id', null],
            'device fingerprint' => ['device_fingerprint', null],
            'part of a word' => ['diagnosisreport', null],
            'lekarz is not lek' => ['lekarz', null],
            'plain' => ['email', null],
            'card id' => ['card_number_id', null],
        ];
    }

    #[DataProvider('columns')]
    public function test_dictionary(string $column, ?string $category): void
    {
        $this->assertSame($category, SensitiveFields::fromFile()->category($column));
    }

    public function test_the_table_tells_a_device_fingerprint_apart(): void
    {
        $dictionary = SensitiveFields::fromFile();

        // Pixelfed: user_devices.fingerprint identifies a browser.
        $this->assertNull($dictionary->category('fingerprint', 'user_devices'));
        $this->assertNull($dictionary->category('fingerprint', 'ssh_keys'));
        $this->assertNull($dictionary->category('fingerprint', 'UserSessions'));
        $this->assertSame('biometric', $dictionary->category('fingerprint', 'employees'));
        $this->assertSame('biometric', $dictionary->category('fingerprint', 'patient_biometrics'));
        // Other columns of such a table are still read.
        $this->assertSame('health', $dictionary->category('diagnosis', 'devices'));
    }

    public function test_migrations_with_types_renames_and_drops(): void
    {
        $schema = (new SchemaReader)->schema([
            'database/migrations/2026_02_01_000000_create_patients_table.php' => <<<'PHP'
                <?php
                use Illuminate\Database\Migrations\Migration;
                use Illuminate\Database\Schema\Blueprint;
                use Illuminate\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('patients', function (Blueprint $table) {
                            $table->id();
                            $table->string('name');
                            $table->text('diagnosis')->nullable();
                            $table->string('pesel', 11)->unique();
                            $table->json('allergies');
                            $table->string('old_notes');
                        });
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('patients');
                    }
                };
                PHP,
            'database/migrations/2026_03_01_000000_change_patients.php' => <<<'PHP'
                <?php
                use Illuminate\Support\Facades\Schema;

                return new class extends Illuminate\Database\Migrations\Migration {
                    public function up(): void
                    {
                        Schema::table('patients', fn ($t) => $t->renameColumn('allergies', 'allergy_list'));
                        Schema::table('patients', function ($table) {
                            $table->dropColumn(['old_notes']);
                            $table->longText('pesel')->change();
                        });
                        Schema::connection('archive')->create('visits', function ($table) {
                            $table->string('symptoms');
                        });
                        Schema::create('drafts', fn ($table) => $table->string('x'));
                        Schema::drop('drafts');
                    }
                };
                PHP,
        ]);

        $this->assertSame(['patients', 'visits'], array_keys($schema));
        $this->assertSame(['name', 'diagnosis', 'pesel', 'allergy_list'], array_keys($schema['patients']));
        $this->assertSame('text', $schema['patients']['diagnosis']['type']);
        $this->assertSame(12, $schema['patients']['diagnosis']['line']);
        $this->assertSame('longtext', $schema['patients']['pesel']['type']);
        $this->assertSame('json', $schema['patients']['allergy_list']['type']);
    }

    public function test_models_in_laravel_10_and_11_style(): void
    {
        $models = (new ModelReader)->models([
            'app/Models/Patient.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
                use Illuminate\Database\Eloquent\Model;
                use Illuminate\Database\Eloquent\Prunable;

                class Patient extends Model
                {
                    use Prunable;
                    protected $fillable = ['name', 'diagnosis'];
                    protected $hidden = ['pesel'];
                    protected function casts(): array
                    {
                        return ['pesel' => 'encrypted', 'allergies' => AsEncryptedArrayObject::class];
                    }
                }
                PHP,
            'app/Models/LabResult.php' => <<<'PHP'
                <?php
                namespace App\Models;
                class LabResult extends BaseModel
                {
                    protected $table = 'results';
                    protected $casts = ['value' => 'encrypted:array'];
                }
                PHP,
            'app/Models/BaseModel.php' => "<?php\nnamespace App\\Models;\nabstract class BaseModel extends \\Illuminate\\Database\\Eloquent\\Model {\n    protected \$guarded = [];\n}\n",
            'app/Services/Report.php' => "<?php\nnamespace App\\Services;\nclass Report extends \\Exception {}\n",
        ]);

        $this->assertSame(['patients', 'results'], array_keys($models));
        $this->assertSame(['pesel' => 'encrypted', 'allergies' => 'Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject'], $models['patients']['casts']);
        $this->assertSame(['pesel'], $models['patients']['hidden']);
        $this->assertSame(['Illuminate\Database\Eloquent\Prunable'], $models['patients']['traits']);
        $this->assertTrue(ModelReader::assignable($models['patients'], 'diagnosis'));
        $this->assertFalse(ModelReader::assignable($models['patients'], 'pesel'));
        // $guarded = [] comes from the parent model.
        $this->assertTrue(ModelReader::assignable($models['results'], 'anything'));
        $this->assertSame(['value' => 'encrypted:array'], $models['results']['casts']);
    }

    public function test_sensitive_logging(): void
    {
        $code = "<?php\n"
            ."Log::info('Saved', ['diagnosis' => \$patient->diagnosis]);\n"
            ."logger(\$patient);\n"
            ."Log::channel('audit')->warning(\$request->input('pesel'));\n"
            ."info(\"Patient {\$patient->id} saved\");\n"
            ."Log::info('Saved patient', ['id' => \$patient->getKey()]);\n"
            ."logger()->debug(\$patient->toArray());\n"
            ."report(\$exception);\n"
            ."\$logger->info(\$patient->diagnosis);\n"
            ."Log::error('Lookup failed', ['patientDiagnosis' => \$x]);\n";

        $issues = (new SensitiveLogging(['diagnosis', 'pesel', 'patientDiagnosis'], ['patient' => 'App\Models\Patient']))->scan(new CodeIndex(['app/Http/Controllers/PatientController.php' => $code]));

        $this->assertSame([
            '2 Log::info() writes diagnosis to the log.',
            '3 logger() writes a whole Patient model to the log.',
            '4 Log::warning() writes pesel to the log.',
            '7 Log::debug() writes a whole Patient model to the log.',
            '10 Log::error() writes patientDiagnosis to the log.',
        ], array_map(static fn (Issue $issue): string => $issue->line.' '.$issue->message, $issues));
    }
}
