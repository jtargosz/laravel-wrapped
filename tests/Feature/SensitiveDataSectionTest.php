<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\SensitiveDataSection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\TestCase;

final class SensitiveDataSectionTest extends TestCase
{
    public const CONTROLLER = 'app/Http/Controllers/PatientController.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_clinic_with_a_plaintext_diagnosis_that_is_logged(): void
    {
        $result = $this->section($this->clinic());
        $fields = [];

        foreach ($result->data['fields'] as $field) {
            $fields[$field['column']] = $field;
        }

        $this->assertSame(['pesel', 'diagnosis'], array_keys($fields));
        $this->assertSame('plaintext', $fields['diagnosis']['status']);
        $this->assertSame('encrypted', $fields['pesel']['status']);
        $this->assertSame([['file' => self::CONTROLLER, 'line' => 42]], $fields['diagnosis']['logged']);
        $this->assertTrue($fields['diagnosis']['new']);
        $this->assertSame(['fields' => 2, 'protected' => 1], array_intersect_key($result->data['summary'], ['fields' => 1, 'protected' => 1]));

        $story = $this->story($result);
        $slide = $story->slide('sensitive-details');
        $this->assertNotNull($slide);
        $this->assertFalse($slide->isPublic());
        $this->assertContains('patients.diagnosis (Health): plaintext, logged in '.self::CONTROLLER.':42, not in $hidden', $slide->lines);
        $this->assertContains('patients.pesel (National identifiers): encrypted, not in $hidden', $slide->lines);
        $resolutions = implode("\n", $story->slide('resolutions')->lines ?? []);
        $this->assertStringContainsString('Add the encrypted cast to patients.diagnosis. The column must be TEXT or larger', $resolutions);
        $this->assertStringContainsString('Stop writing patients.diagnosis to the log ('.self::CONTROLLER.':42)', $resolutions);

        $public = $this->story($result, true);
        $this->assertNull($public->slide('sensitive-map'));
        $this->assertNull($public->slide('sensitive-details'));
    }

    public function test_after_the_cast_the_public_card_says_all_encrypted(): void
    {
        $repository = $this->clinic();
        $repository->write('app/Models/Patient.php', $this->model("'pesel' => 'encrypted', 'diagnosis' => 'encrypted'"));
        $repository->write(self::CONTROLLER, $this->controller("Log::info('Visit saved', ['patient' => \$patient->getKey()]);"));
        $repository->commit('Encrypt the diagnosis', '2026-09-02T10:00:00+02:00');

        $result = $this->section($repository);
        $public = $this->story($result, true);
        $slide = $public->slide('sensitive-map');

        $this->assertNotNull($slide);
        $this->assertTrue($slide->isPublic());
        $this->assertSame('100%', $slide->headline);
        $this->assertSame('2 sensitive fields, all encrypted in their models.', $slide->lines[0]);
        $this->assertContains('data-guardian', array_column($public->badges, 'id'));

        foreach (CardFormat::cases() as $format) {
            $svg = $this->app->make(CardRenderer::class)->render($public, $slide, $format);

            // No category name or column name without show_sensitive_categories.
            foreach (['Health', 'identifiers', 'diagnosis', 'pesel', 'patients'] as $word) {
                $this->assertStringNotContainsString($word, $svg, $format->value);
            }
        }

        $this->app['config']->set('wrapped.cards.show_sensitive_categories', true);
        $named = $this->story($this->section($repository), true)->slide('sensitive-map');
        $this->assertSame('Categories: National identifiers, Health.', $named?->lines[1]);
    }

    public function test_privacy_shipped_this_period(): void
    {
        $repository = $this->clinic();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0', 'owen-it/laravel-auditing' => 'v14.0.0']));
        $repository->write('routes/console.php', "<?php\nSchedule::command('model:prune')->daily();\n");
        $repository->write('app/Models/Patient.php', $this->model("'pesel' => 'encrypted', 'diagnosis' => 'encrypted'"));
        $repository->commit('Auditing and retention', '2026-10-02T10:00:00+02:00');

        $result = $this->section($repository);
        $slide = $this->story($result, true)->slide('privacy-shipped');

        $this->assertSame(['audit-log', 'retention'], $result->data['shipped']);
        $this->assertNotNull($slide);
        $this->assertSame(['Added an audit log.', 'Added data retention (pruning old records).'], $slide->lines);
        $this->assertContains('privacy-by-design', array_column($this->story($result, true)->badges, 'id'));
    }

    public function test_mass_assignment_from_the_code_section_and_schema_dumps(): void
    {
        $repository = $this->clinic();
        $repository->write('database/schema/mysql-schema.sql', "CREATE TABLE x (id int);\n");
        $repository->commit('Squash', '2026-10-02T10:00:00+02:00');

        $code = SectionResult::ok('code-security', ['open' => [[
            'check' => 'mass-assignment-request-all', 'file' => self::CONTROLLER, 'line' => 30, 'snippet' => 'Patient::create($request->all());',
        ]]]);
        $result = $this->section($repository, $code);
        $diagnosis = array_values(array_filter($result->data['fields'], static fn (array $field): bool => $field['column'] === 'diagnosis'))[0];

        $this->assertSame([['file' => self::CONTROLLER, 'line' => 30]], $diagnosis['massAssigned']);
        $this->assertSame('schema-dump', $result->notes[0]['code']);
        $this->assertStringContainsString('Fill Patient from validated fields only ('.self::CONTROLLER.':30): diagnosis', implode("\n", $this->story($result)->slide('resolutions')->lines ?? []));
    }

    /**
     * The demo of the plan: patients.diagnosis without a cast, pesel with
     * `encrypted`, and the diagnosis written to the log at line 42.
     */
    public function clinic(): GitRepoBuilder
    {
        $repository = $this->repository();
        $repository->write('composer.lock', Locks::composer(['laravel/framework' => 'v13.46.0']));
        $repository->write('routes/web.php', "<?php\n");
        $repository->commit('Start', '2025-11-02T10:00:00+01:00');
        $repository->write('database/migrations/2026_02_01_000000_create_patients_table.php', "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('patients', function (Blueprint \$table) {\n            \$table->id();\n            \$table->string('name');\n            \$table->text('pesel');\n            \$table->text('diagnosis')->nullable();\n            \$table->timestamps();\n        });\n    }\n};\n");
        $repository->write('app/Models/Patient.php', $this->model("'pesel' => 'encrypted'"));
        $repository->write(self::CONTROLLER, $this->controller("Log::info('Visit saved', ['diagnosis' => \$patient->diagnosis]);"));
        $repository->commit('Patients', '2026-02-10T10:00:00+01:00');

        return $repository;
    }

    private function model(string $casts): string
    {
        return "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Patient extends Model\n{\n    protected \$fillable = ['name', 'diagnosis'];\n\n    protected function casts(): array\n    {\n        return [".$casts."];\n    }\n}\n";
    }

    /**
     * A controller with the log call on line 42.
     */
    private function controller(string $log): string
    {
        $lines = ['<?php', '', 'namespace App\Http\Controllers;', '', 'use App\Models\Patient;', 'use Illuminate\Support\Facades\Log;', '', 'class PatientController', '{', '    public function update(Patient $patient)', '    {'];

        while (count($lines) < 41) {
            $lines[] = '        // ...';
        }

        return implode("\n", [...$lines, '        '.$log, '    }', '}', '']);
    }

    private function section(GitRepoBuilder $repository, ?SectionResult $code = null): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve(null);
        $info = (new RepositoryInspector($git))->inspect($repository->root(), new Notes);
        $snapshot = new Snapshot('test', 'test', []);

        if ($code !== null) {
            $snapshot = $snapshot->withSection($code);
        }

        return $this->app->make(SensitiveDataSection::class)->run(new SectionContext(
            $period, $info, $clock, $snapshot,
            config: (array) $this->app['config']->get('wrapped'),
        ));
    }

    private function story(SectionResult $sensitive, bool $public = false): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Clinic', 'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'key' => '2026', 'label' => '2026 so far']]))
            ->withSection(SectionResult::ok('activity', ['commits' => 4]))
            ->withSection($sensitive);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }
}
