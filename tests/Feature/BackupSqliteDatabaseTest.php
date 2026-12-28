<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/**
 * The production SQLite file holds this app's only copy of its data, so it is copied
 * nightly by the scheduler. The copy uses SQLite's online backup API
 * (consistent even with writers active) and keeps the newest N files.
 */
class BackupSqliteDatabaseTest extends TestCase
{
    public function test_it_copies_a_file_database_and_prunes_old_copies(): void
    {
        $dir = sys_get_temp_dir().'/engage-backup-'.uniqid();
        mkdir($dir);
        $backups = $dir.'/backups';
        mkdir($backups);
        $db = $dir.'/database.sqlite';

        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec("insert into t (name) values ('kept')");
        $source->close();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        foreach (['2020-01-01', '2020-01-02', '2020-01-03'] as $day) {
            touch($backups."/engage-{$day}.sqlite");
        }

        $this->artisan('engage:backup-database', ['--keep' => 2])
            ->expectsOutputToContain('Backup written to')
            ->assertSuccessful();

        $written = array_values(array_filter(glob($backups.'/engage-'.now()->format('Y-m-d').'-*.sqlite') ?: []));
        $this->assertCount(1, $written, 'each run writes its own timestamped copy, so a second run the same day cannot overwrite the first');
        $today = $written[0];

        $copy = new \SQLite3($today, SQLITE3_OPEN_READONLY);
        $this->assertSame('kept', $copy->querySingle('select name from t'));
        $copy->close();

        $remaining = array_map('basename', glob($backups.'/engage-*.sqlite') ?: []);
        sort($remaining);
        $this->assertSame(['engage-2020-01-03.sqlite', basename($today)], $remaining);
    }

    public function test_it_does_nothing_for_an_in_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        $this->artisan('engage:backup-database')
            ->expectsOutputToContain('nothing to back up')
            ->assertSuccessful();
    }

    public function test_no_copy_is_never_a_success(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', '/nonexistent-folder/engage.sqlite');
        $this->artisan('engage:backup-database')->expectsOutputToContain('NO copy')->assertFailed();

        config()->set('database.default', 'pgsql');
        $this->artisan('engage:backup-database')->assertFailed();
    }

    public function test_it_is_scheduled_nightly(): void
    {
        // routes/console.php is only read once a console command has run.
        $this->artisan('schedule:list')->run();

        $events = collect(Schedule::events())->map(fn ($e) => [$e->command, $e->expression]);

        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e[0], 'engage:backup-database') && $e[1] === '50 2 * * *'));
    }
}
