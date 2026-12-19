<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jtargosz\Wrapped\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that the MySQL and PostgreSQL services of CI and Docker answer.
 * The database sections (Task 13 and later) add their own tests here.
 */
#[Group('db')]
final class DatabaseServicesTest extends TestCase
{
    #[DataProvider('drivers')]
    public function test_database_service_answers(string $driver): void
    {
        $connection = $this->databaseConnection($driver);

        $row = DB::connection($connection)->selectOne('select 1 as answer');

        $this->assertSame(1, (int) $row->answer);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function drivers(): array
    {
        return [
            'MySQL' => ['mysql'],
            'PostgreSQL' => ['pgsql'],
        ];
    }
}
