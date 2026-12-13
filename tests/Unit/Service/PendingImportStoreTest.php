<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\PendingImportStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** The file of an import between its preview and its confirmation: private, tied to the session and with an expiry. */
final class PendingImportStoreTest extends TestCase
{
    private string $tmp;
    private string $legacy;
    private PendingImportStore $store;
    private Session $session;

    protected function setUp(): void
    {
        $this->tmp     = sys_get_temp_dir() . '/atica-pending-' . bin2hex(random_bytes(4));
        $this->legacy  = $this->tmp . '-legacy';
        $this->store   = new PendingImportStore($this->tmp, $this->legacy);
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        foreach ([$this->store->directory(), $this->legacy, $this->tmp] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                is_file($file) && unlink($file);
            }
            is_dir($dir) && rmdir($dir);
        }
    }

    public function testWhatIsSavedIsReadBackOnlyFromTheSameSession(): void
    {
        $id = $this->store->save($this->session, 'teachers', 'contenido');

        self::assertSame('contenido', $this->store->read($this->session, 'teachers', $id));
        self::assertNull($this->store->read(new Session(new MockArraySessionStorage()), 'teachers', $id), 'Another session does not see it.');
        self::assertNull($this->store->read($this->session, 'students', $id), 'Nor does another kind of import.');
    }

    public function testFolderAndFileAreOnlyReadableByTheServerUser(): void
    {
        $this->store->save($this->session, 'teachers', 'x');

        self::assertSame('0700', substr(\sprintf('%o', fileperms($this->store->directory())), -4));
        $files = glob($this->store->directory() . '/*') ?: [];
        self::assertCount(1, $files);
        self::assertSame('0600', substr(\sprintf('%o', fileperms($files[0])), -4));
    }

    public function testTakeDeletesTheFileAndCannotBeRepeated(): void
    {
        $id = $this->store->save($this->session, 'teachers', 'x');

        self::assertSame('x', $this->store->take($this->session, 'teachers', $id));
        self::assertNull($this->store->take($this->session, 'teachers', $id));
        self::assertSame([], glob($this->store->directory() . '/*') ?: []);
    }

    public function testIdsThatAreNotUuidsAreRefused(): void
    {
        $this->store->save($this->session, 'teachers', 'x');
        $this->session->set('pending_import.teachers', '../../etc/passwd');

        self::assertNull($this->store->read($this->session, 'teachers', '../../etc/passwd'));
    }

    public function testAKindThatCouldBeAPathIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->save($this->session, '../teachers', 'x');
    }

    public function testAFileOlderThanAnHourHasExpiredAndIsPurgedOnTheNextSave(): void
    {
        $id   = $this->store->save($this->session, 'teachers', 'old');
        $file = (glob($this->store->directory() . '/*') ?: [])[0];
        touch($file, time() - PendingImportStore::TTL_SECONDS - 60);

        self::assertNull($this->store->read($this->session, 'teachers', $id), 'Expired: it can no longer be confirmed.');

        $this->store->save(new Session(new MockArraySessionStorage()), 'teachers', 'new');

        self::assertFileDoesNotExist($file);
    }

    /** What the worker runs every quarter of an hour: abandoned files go without anybody importing again. */
    public function testPurgeStaleDeletesTheExpiredAndKeepsTheRecent(): void
    {
        $old = $this->save('old');
        $new = $this->save('new');
        touch($old, time() - PendingImportStore::TTL_SECONDS - 60);

        $this->store->purgeStale();

        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
    }

    public function testFilesLeftInTheFolderOfEarlierVersionsArePurgedToo(): void
    {
        mkdir($this->legacy, 0755, true);
        $old = $this->legacy . '/abandoned.csv';
        $new = $this->legacy . '/recent.csv';
        file_put_contents($old, 'personal data');
        file_put_contents($new, 'personal data');
        touch($old, time() - PendingImportStore::TTL_SECONDS - 60);

        $this->store->purgeStale();

        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
    }

    public function testPurgeStaleWithNothingThereDoesNothing(): void
    {
        $this->store->purgeStale();

        self::assertDirectoryDoesNotExist($this->store->directory());
    }

    /** Saves a file under its own session and returns its path. */
    private function save(string $content): string
    {
        $session = new Session(new MockArraySessionStorage());
        $id      = $this->store->save($session, 'teachers', $content);

        return $this->store->directory() . '/teachers-' . $id;
    }
}
