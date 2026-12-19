<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Project\ProjectName;
use Jtargosz\Wrapped\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

final class ProjectNameTest extends TestCase
{
    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            TemporaryDirectory::delete($directory);
        }

        parent::tearDown();
    }

    public function test_config_comes_first(): void
    {
        $directory = $this->folder('shop', ['name' => 'acme/shop']);

        $this->assertSame('Acme Shop', ProjectName::resolve(' Acme Shop ', 'Shop Admin', $directory));
    }

    public function test_app_name_comes_before_composer(): void
    {
        $directory = $this->folder('shop', ['name' => 'acme/shop']);

        $this->assertSame('Shop Admin', ProjectName::resolve(null, 'Shop Admin', $directory));
    }

    public function test_skeleton_app_name_is_skipped(): void
    {
        $directory = $this->folder('shop', ['name' => 'acme/shop']);

        $this->assertSame('acme/shop', ProjectName::resolve('', 'Laravel', $directory));
    }

    public function test_same_vendor_and_package_reads_as_one_word(): void
    {
        $directory = $this->folder('pixelfed', ['name' => 'pixelfed/pixelfed']);

        $this->assertSame('pixelfed', ProjectName::resolve(null, null, $directory));
    }

    public function test_skeleton_composer_name_falls_back_to_the_folder(): void
    {
        $directory = $this->folder('clinic', ['name' => 'laravel/laravel']);

        $this->assertSame('clinic', ProjectName::resolve(null, 'Laravel', $directory));
    }

    public function test_folder_name_without_composer_json(): void
    {
        $directory = $this->folder('my-blog', null);

        $this->assertSame('my-blog', ProjectName::resolve(null, null, $directory.DIRECTORY_SEPARATOR));
    }

    public function test_broken_composer_json_falls_back_to_the_folder(): void
    {
        $directory = $this->folder('broken', null);
        file_put_contents($directory.DIRECTORY_SEPARATOR.'composer.json', '{not json');

        $this->assertSame('broken', ProjectName::resolve(null, null, $directory));
    }

    /**
     * @param  array<string, mixed>|null  $composer
     */
    private function folder(string $name, ?array $composer): string
    {
        $base = TemporaryDirectory::create();
        $this->directories[] = $base;
        $directory = $base.DIRECTORY_SEPARATOR.$name;
        mkdir($directory);

        if ($composer !== null) {
            file_put_contents($directory.DIRECTORY_SEPARATOR.'composer.json', json_encode($composer));
        }

        return $directory;
    }
}
