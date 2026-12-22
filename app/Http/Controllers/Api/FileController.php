<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RemoteFileManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * File manager for a project's folder on its server (SFTP). Any signed-in user can use it on
 * the projects in their own workspace; every change is written to the project's event log.
 */
class FileController extends Controller
{
    /** Largest single upload (also limited by PHP's upload_max_filesize / post_max_size). */
    private const MAX_UPLOAD_KB = 51200;

    public function __construct(private RemoteFileManager $files)
    {
    }

    public function index(Request $request, int $project): JsonResponse
    {
        return $this->ok($this->files->list($project, (string) $request->query('path', '')));
    }

    public function show(Request $request, int $project): JsonResponse
    {
        return $this->ok($this->files->read($project, $this->path($request)));
    }

    public function save(Request $request, int $project): JsonResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:2000'],
            'content' => ['present', 'nullable', 'string'],
            'hash' => ['required', 'string', 'max:64'],
            'eol' => ['nullable', 'in:lf,crlf'],
        ]);

        return $this->ok($this->files->save(
            $project,
            $data['path'],
            (string) ($data['content'] ?? ''),
            $data['hash'],
            ($data['eol'] ?? 'lf') === 'crlf' ? "\r\n" : "\n"
        ));
    }

    public function download(Request $request, int $project): StreamedResponse
    {
        $path = $this->path($request);
        $name = $this->files->assertFile($project, $path);

        return response()->streamDownload(function () use ($project, $path): void {
            $this->files->download($project, $path, static function (string $chunk): void {
                echo $chunk;
                @flush();
            });
        }, $name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }

    public function upload(Request $request, int $project): JsonResponse
    {
        $request->validate([
            'path' => ['nullable', 'string', 'max:2000'],
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'max:' . self::MAX_UPLOAD_KB],
        ], [
            'files.required' => 'Choose at least one file to upload.',
            'files.*.max' => 'Each file must be 50 MB or smaller.',
            'files.*.uploaded' => 'A file failed to upload (it may be larger than the server allows).',
        ]);

        $list = [];
        foreach ((array) $request->file('files') as $file) {
            $list[] = ['name' => $file->getClientOriginalName(), 'tmp' => $file->getRealPath(), 'size' => (int) $file->getSize()];
        }

        return $this->ok($this->files->upload($project, (string) $request->input('path', ''), $list, $request->boolean('overwrite')));
    }

    public function create(Request $request, int $project): JsonResponse
    {
        $data = $request->validate([
            'path' => ['nullable', 'string', 'max:2000'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:file,folder'],
        ]);

        return $this->ok($this->files->create($project, (string) ($data['path'] ?? ''), $data['name'], $data['type']));
    }

    public function rename(Request $request, int $project): JsonResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:2000'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        return $this->ok($this->files->rename($project, $data['path'], $data['name']));
    }

    public function destroy(Request $request, int $project): JsonResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:2000'],
            'confirm' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->ok($this->files->delete($project, $data['path'], (string) ($data['confirm'] ?? '')));
    }

    private function path(Request $request): string
    {
        $path = trim((string) $request->input('path', ''));
        if ($path === '') {
            throw new InvalidArgumentException('Choose a file.');
        }

        return $path;
    }

    private function ok(mixed $result): JsonResponse
    {
        return response()->json(['ok' => true, 'result' => $result]);
    }
}
