<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Real-app regression: migrations build SQL from table names and case lists
// the code itself provides (BookStack, Koel). No request input reaches them.
return new class extends Migration
{
    public function up(): void
    {
        $prefix = DB::getTablePrefix();
        DB::statement("ALTER TABLE {$prefix}pages ENGINE = InnoDB;");

        $cases = 'WHEN 1 THEN 2';
        DB::table('songs')->update(['mime_type' => DB::raw("CASE id $cases END")]);

        foreach (DB::table('settings')->get() as $setting) {
            $value = unserialize($setting->value);
        }

        exec('php artisan cache:clear --store='.$prefix);
    }
};
