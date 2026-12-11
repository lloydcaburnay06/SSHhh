<?php

use App\Services\RemoteFileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('normalises paths without ever climbing above the project folder', function () {
    expect(RemoteFileManager::normalize(''))->toBe('')
        ->and(RemoteFileManager::normalize('/'))->toBe('')
        ->and(RemoteFileManager::normalize('./app//Http/../Models/'))->toBe('app/Models')
        ->and(RemoteFileManager::normalize('a\\b'))->toBe('a/b');

    expect(fn () => RemoteFileManager::normalize('../etc/passwd'))->toThrow(InvalidArgumentException::class);
    expect(fn () => RemoteFileManager::normalize('app/../../x'))->toThrow(InvalidArgumentException::class);
    expect(fn () => RemoteFileManager::normalize("a\0b"))->toThrow(InvalidArgumentException::class);
});

it('rejects unsafe names and recognises binary content', function () {
    expect(RemoteFileManager::validName(' notes.txt '))->toBe('notes.txt');
    foreach (['', '.', '..', 'a/b', 'a\\b', "a\nb", str_repeat('x', 256)] as $bad) {
        expect(fn () => RemoteFileManager::validName($bad))->toThrow(InvalidArgumentException::class);
    }
    expect(RemoteFileManager::isInside('/srv/app', '/srv/app'))->toBeTrue()
        ->and(RemoteFileManager::isInside('/srv/app', '/srv/app/x'))->toBeTrue()
        ->and(RemoteFileManager::isInside('/srv/app', '/srv/apple'))->toBeFalse();
    expect(RemoteFileManager::looksBinary("<?php\necho 'hé';"))->toBeFalse()
        ->and(RemoteFileManager::looksBinary("PNG\0\0data"))->toBeTrue();
});

it('only works on projects in the signed-in user\'s workspace', function () {
    $owner = signIn();
    $id = $this->postJson('/api/projects', projectPayload())->json('project.id');

    signIn(); // someone else
    $this->getJson("/api/projects/{$id}/files")->assertStatus(422)->assertJson(['ok' => false, 'error' => 'Project not found.']);
});

/*
 * End-to-end against a real SSH server. Runs when FM_SSH_HOST is set, e.g.
 * FM_SSH_HOST=127.0.0.1 FM_SSH_USER=sshtest FM_SSH_PASS=… FM_SSH_ROOT=/home/sshtest/www/app
 * The root must contain index.php, win.txt (CRLF), blob.bin, a symlink "escape" pointing
 * outside the root and a symlink "storelink" pointing to its storage/ folder. Optional
 * FM_SSH_DELLINK / FM_SSH_DELLINK_TARGET (server on this machine) test deleting a symlink.
 */
describe('over SFTP', function () {
    beforeEach(function () {
        if (! getenv('FM_SSH_HOST')) {
            $this->markTestSkipped('Set FM_SSH_HOST to run the SFTP tests.');
        }
        signIn();
        $this->pid = $this->postJson('/api/projects', projectPayload([
            'ssh_host' => getenv('FM_SSH_HOST'),
            'ssh_username' => getenv('FM_SSH_USER'),
            'ssh_password' => getenv('FM_SSH_PASS'),
            'remote_path' => getenv('FM_SSH_ROOT'),
            'environment' => 'staging',
        ]))->json('project.id');
        $this->base = "/api/projects/{$this->pid}/files";
    });

    it('lists, reads, edits with conflict detection, and keeps line endings', function () {
        $list = $this->getJson($this->base)->assertOk()->json('result');
        $names = array_column($list['entries'], 'type', 'name');
        expect($names)->toMatchArray(['storage' => 'dir', 'index.php' => 'file', 'escape' => 'link', 'storelink' => 'dir']);
        expect($list['entries'][0]['type'])->toBe('dir'); // folders first

        // Outside the project folder is refused, by ".." and by symlink
        $this->getJson($this->base.'?path=../outside')->assertStatus(422);
        $this->getJson($this->base.'?path=escape')->assertStatus(422)->assertJsonPath('error', "'escape' points outside the project folder, so it can't be opened here.");
        $this->getJson($this->base.'/content?path=escape/secret.txt')->assertStatus(422);

        $blob = $this->getJson($this->base.'/content?path=blob.bin')->assertOk()->json('result');
        expect($blob['editable'])->toBeFalse();

        $win = $this->getJson($this->base.'/content?path=win.txt')->assertOk()->json('result');
        expect($win['eol'])->toBe("\r\n");
        $this->putJson($this->base.'/content', ['path' => 'win.txt', 'content' => "line1\nline2\nline3\n", 'hash' => $win['hash'], 'eol' => 'crlf'])
            ->assertOk()->assertJsonPath('result.size', 21);
        expect($this->getJson($this->base.'/content?path=win.txt')->json('result.content'))->toBe("line1\r\nline2\r\nline3\r\n");

        $file = $this->getJson($this->base.'/content?path=index.php')->assertOk()->json('result');
        $saved = $this->putJson($this->base.'/content', ['path' => 'index.php', 'content' => "<?php echo 2;\n", 'hash' => $file['hash']])
            ->assertOk()->json('result');
        expect($saved['backup'])->toStartWith("~/.sshhh-backups/{$this->pid}/index.php.");

        // Saving again with the old hash means someone else's change would be lost
        $this->putJson($this->base.'/content', ['path' => 'index.php', 'content' => 'x', 'hash' => $file['hash']])
            ->assertStatus(409);

        // Put it back for the next run
        $this->putJson($this->base.'/content', ['path' => 'index.php', 'content' => "<?php echo 1;\n", 'hash' => $saved['hash']])->assertOk();
        $this->putJson($this->base.'/content', ['path' => 'win.txt', 'content' => "line1\nline2\n", 'hash' => sha1("line1\r\nline2\r\nline3\r\n"), 'eol' => 'crlf'])->assertOk();

        expect(DB::table('event_logs')->where('project_id', $this->pid)->where('event_type', 'file_saved')->count())->toBe(4);
    });

    it('creates, uploads, renames, downloads and deletes', function () {
        $dir = 'fm-test-'.uniqid();
        $this->postJson($this->base, ['path' => '', 'name' => $dir, 'type' => 'folder'])->assertOk();
        $this->postJson($this->base, ['path' => '', 'name' => $dir, 'type' => 'folder'])->assertStatus(409);
        $this->postJson($this->base, ['path' => $dir, 'name' => '../x', 'type' => 'file'])->assertStatus(422);
        $this->postJson($this->base, ['path' => $dir, 'name' => 'a.txt', 'type' => 'file'])->assertOk()->assertJsonPath('result.path', "{$dir}/a.txt");

        $up = fn (bool $overwrite) => $this->post($this->base.'/upload', [
            'path' => $dir,
            'overwrite' => $overwrite ? '1' : '0',
            'files' => [UploadedFile::fake()->createWithContent('a.txt', 'uploaded!'), UploadedFile::fake()->createWithContent('b.txt', 'bee')],
        ], ['Accept' => 'application/json']);
        $up(false)->assertStatus(409)->assertJsonPath('ok', false);
        $up(true)->assertOk()->assertJsonPath('result.uploaded', ["{$dir}/a.txt", "{$dir}/b.txt"]);

        $this->get($this->base.'/download?path='.urlencode("{$dir}/a.txt"))->assertOk()->assertStreamedContent('uploaded!');

        $this->patchJson($this->base, ['path' => "{$dir}/b.txt", 'name' => 'a.txt'])->assertStatus(409);
        $this->patchJson($this->base, ['path' => "{$dir}/b.txt", 'name' => 'c.txt'])->assertOk()->assertJsonPath('result.path', "{$dir}/c.txt");

        $this->deleteJson($this->base, ['path' => "{$dir}/c.txt"])->assertOk();
        $this->deleteJson($this->base, ['path' => ''])->assertStatus(422);
        $this->deleteJson($this->base, ['path' => $dir])->assertStatus(422); // folder name not typed
        $this->deleteJson($this->base, ['path' => $dir, 'confirm' => $dir])->assertOk();
        $this->getJson($this->base.'?path='.$dir)->assertStatus(422);

        $types = DB::table('event_logs')->where('project_id', $this->pid)->pluck('event_type')->all();
        expect($types)->toContain('folder_created', 'file_created', 'file_uploaded', 'file_renamed', 'file_deleted', 'folder_deleted');

        // Deleting a symlink removes only the link, never the folder outside it points to
        if ($link = getenv('FM_SSH_DELLINK')) {
            $linkPath = getenv('FM_SSH_ROOT').'/'.$link;
            is_link($linkPath) || symlink(getenv('FM_SSH_DELLINK_TARGET'), $linkPath); // local sshd only
            $this->deleteJson($this->base, ['path' => $link])->assertOk();
            expect(file_exists(getenv('FM_SSH_DELLINK_TARGET')))->toBeTrue();
        }
    });
});
