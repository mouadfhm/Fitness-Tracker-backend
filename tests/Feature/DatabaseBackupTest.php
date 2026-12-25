<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_writes_a_gzipped_dump_and_deletes_backups_past_the_keep_window(): void
    {
        if ((new ExecutableFinder)->find(config('backup.dump_binary')) === null) {
            $this->markTestSkipped('mysqldump is not installed here.');
        }

        $disk = Storage::fake('backups');
        config(['backup.disk' => 'backups', 'backup.path' => 'db', 'backup.keep_days' => 14]);

        $old = 'db/fitness-20200101-000000.sql.gz';
        $disk->put($old, 'old');
        touch($disk->path($old), now()->subDays(30)->getTimestamp());
        $disk->put('db/notes.txt', 'not a backup');
        touch($disk->path('db/notes.txt'), now()->subDays(30)->getTimestamp());

        $this->artisan('db:backup')->assertSuccessful();

        $backups = collect($disk->files('db'))->filter(fn ($file) => str_ends_with($file, '.sql.gz'))->values();
        $this->assertCount(1, $backups);
        $this->assertNotSame($old, $backups->first());
        $this->assertTrue($disk->exists('db/notes.txt'));
        $this->assertStringContainsString('CREATE TABLE `users`', gzdecode($disk->get($backups->first())));
    }

    public function test_a_failed_dump_fails_the_command_and_writes_nothing(): void
    {
        $disk = Storage::fake('backups');
        config(['backup.disk' => 'backups', 'backup.dump_binary' => 'false']);

        $this->artisan('db:backup')->assertFailed();

        $this->assertSame([], $disk->allFiles());
    }
}
