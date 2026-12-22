<?php

use App\Services\ProjectRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('puts the project that ran a command most recently first', function () {
    signIn();
    $ids = [];
    foreach (['A', 'B', 'C'] as $name) {
        $ids[$name] = $this->postJson('/api/projects', projectPayload(['name' => $name]))->json('project.id');
    }
    $order = fn () => array_column($this->getJson('/api/projects')->json('projects'), 'name');
    $before = $order();

    app(ProjectRepository::class)->moveToTop($ids['C']);
    expect($order()[0])->toBe('C');

    app(ProjectRepository::class)->moveToTop($ids['A']);
    expect(array_slice($order(), 0, 2))->toBe(['A', 'C']);

    // Already first: nothing changes
    app(ProjectRepository::class)->moveToTop($ids['A']);
    expect(array_slice($order(), 0, 2))->toBe(['A', 'C']);

    // Dragging still works afterwards
    $this->postJson('/api/projects/reorder', ['ordered_ids' => [$ids['B'], $ids['A'], $ids['C']]])->assertOk();
    expect($order())->toBe(['B', 'A', 'C']);
    expect($before)->toHaveCount(3);
});

it('does not move another user\'s projects', function () {
    $other = signIn();
    $theirs = $this->postJson('/api/projects', projectPayload(['name' => 'Theirs']))->json('project.id');
    $this->postJson('/api/projects', projectPayload(['name' => 'Theirs 2']))->assertCreated();

    signIn();
    $this->postJson('/api/projects', projectPayload(['name' => 'Mine']))->assertCreated();
    app(ProjectRepository::class)->moveToTop($theirs);
    expect(array_column($this->getJson('/api/projects')->json('projects'), 'name'))->toBe(['Mine']);
});

it('moves a project to the top when a command actually runs on it', function () {
    if (! getenv('FM_SSH_HOST')) {
        $this->markTestSkipped('Set FM_SSH_HOST to run the SSH tests.');
    }
    signIn();
    $ssh = ['ssh_host' => getenv('FM_SSH_HOST'), 'ssh_username' => getenv('FM_SSH_USER'), 'ssh_password' => getenv('FM_SSH_PASS'), 'remote_path' => getenv('FM_SSH_ROOT'), 'environment' => 'staging'];
    $this->postJson('/api/projects', projectPayload(['name' => 'First'] + $ssh))->assertCreated();
    $last = $this->postJson('/api/projects', projectPayload(['name' => 'Last'] + $ssh))->json('project.id');
    $names = fn () => array_column($this->getJson('/api/projects')->json('projects'), 'name');
    expect($names())->toBe(['First', 'Last']);

    $this->postJson("/api/projects/{$last}/execute", ['mode' => 'adhoc_command', 'adhoc_command' => 'echo hi'])->assertOk();
    expect($names())->toBe(['Last', 'First']);
});
