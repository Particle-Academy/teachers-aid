<?php

declare(strict_types=1);

namespace ParticleAcademy\TeachersAid\Tests\Feature\IncompleteTurnsTest;

use ParticleAcademy\TeachersAid\Agent\TeachersAid;
use ParticleAcademy\TeachersAid\Agent\TurnResult;
use ParticleAcademy\TeachersAid\Chat\ChatResponse;
use ParticleAcademy\TeachersAid\Chat\Message;
use ParticleAcademy\TeachersAid\Chat\ToolCall;
use ParticleAcademy\TeachersAid\Drivers\PrismChatDriver;
use ParticleAcademy\TeachersAid\Plan\ChangePlan;
use ParticleAcademy\TeachersAid\Tests\Fixtures\ScriptedDriver;
use ParticleAcademy\TeachersAid\Tests\Fixtures\FakeCourse;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\ToolCall as PrismToolCall;

dataset('incomplete provider endings', [
    'refused' => [FinishReason::Refusal, 'refused'],
    'blocked' => [FinishReason::ContentFilter, 'blocked'],
    'cut off' => [FinishReason::Length, 'token limit'],
    'paused' => [FinishReason::Pause, 'paused'],
    'error' => [FinishReason::Error, 'error'],
    'other' => [FinishReason::Other, 'did not complete'],
    'unknown' => [FinishReason::Unknown, 'did not complete'],
]);

test('the prism driver preserves each incomplete provider ending', function (FinishReason $reason): void {
    Prism::fake([TextResponseFake::make()->withText('Partial text.')->withFinishReason($reason)]);

    $response = (new PrismChatDriver())->send([Message::user('Help me write a lesson.')]);

    $this->assertSame($reason->value, $response->finishReason);
    $this->assertSame('Partial text.', $response->text);
})->with('incomplete provider endings');

test('an incomplete provider reply is an unfinished turn rather than an answer', function (FinishReason $reason, string $notice): void {
    Prism::fake([TextResponseFake::make()->withText('An unfinished answer.')->withFinishReason($reason)]);

    $result = (new TeachersAid(new PrismChatDriver()))->respondTo(Message::user('Help me write a lesson.'));

    $this->assertStringContainsString('unfinished', $result->reply);
    $this->assertStringContainsString($notice, $result->reply);
    $this->assertStringNotContainsString('An unfinished answer.', $result->reply);
    $this->assertFalse($result->completed);
    $this->assertSame($reason->value, $result->finishReason);
    $this->assertSame(1, $result->steps);
    $this->assertFalse($result->hitStepLimit);
    $this->assertFalse($result->hasProposals());
    $this->assertFalse($result->toArray()['completed']);
    $this->assertSame($reason->value, $result->toArray()['finish_reason']);
})->with('incomplete provider endings');

test('an incomplete ending cannot execute the tools bundled with its reply', function (FinishReason $reason): void {
    $driver = new ScriptedDriver([
        new ChatResponse('Not a completed answer.', [
            new ToolCall('bad', 'propose_course', ['title' => 'Must not be proposed']),
        ], finishReason: $reason->value),
        new ChatResponse('Must not be requested.', finishReason: 'stop'),
    ]);

    $result = (new TeachersAid($driver))->respondTo(Message::user('Create a course.'));

    $this->assertFalse($result->completed);
    $this->assertFalse($result->hasProposals());
    $this->assertCount(1, $driver->calls);
    $this->assertSame(0, FakeCourse::query()->count());
})->with('incomplete provider endings');

test('a later incomplete reply neither repeats an earlier answer nor discards earlier proposals', function (): void {
    $driver = new ScriptedDriver([
        new ChatResponse('I will check this.', [
            new ToolCall('first', 'propose_course', ['title' => 'Draft course', 'ref' => 'draft']),
        ], finishReason: 'tool-calls'),
        new ChatResponse('', finishReason: 'refusal'),
    ]);

    $result = (new TeachersAid($driver))->respondTo(Message::user('Create a course.'));

    $this->assertFalse($result->completed);
    $this->assertStringContainsString('refused', $result->reply);
    $this->assertStringNotContainsString('I will check this.', $result->reply);
    $this->assertSame(1, $result->plan->count());
    $this->assertSame('Draft course', $result->plan->operations()[0]->attributes['title']);
    $this->assertCount(2, $driver->calls);
    $this->assertSame(0, FakeCourse::query()->count());
});

test('a future or empty explicit ending is not silently treated as success', function (string $reason): void {
    $driver = new ScriptedDriver([new ChatResponse('Incomplete.', finishReason: $reason)]);

    $result = (new TeachersAid($driver))->respondTo(Message::user('Help.'));

    $this->assertFalse($result->completed);
    $this->assertStringContainsString('unfinished', $result->reply);
    $this->assertSame($reason, $result->finishReason);
})->with(['future-ending', '']);

test('a reported normal stop remains a completed answer', function (): void {
    Prism::fake([TextResponseFake::make()->withText('A completed answer.')->withFinishReason(FinishReason::Stop)]);

    $result = (new TeachersAid(new PrismChatDriver()))->respondTo(Message::user('Help.'));

    $this->assertSame('A completed answer.', $result->reply);
    $this->assertTrue($result->completed);
    $this->assertSame('stop', $result->finishReason);
    $this->assertTrue($result->toArray()['completed']);
});

test('a reported tool call still runs the agent owned loop before the final answer', function (): void {
    Prism::fake([
        TextResponseFake::make()->withFinishReason(FinishReason::ToolCalls)->withToolCalls([
            new PrismToolCall('draft', 'propose_course', ['title' => 'Draft course', 'ref' => 'draft']),
        ]),
        TextResponseFake::make()->withText('Ready for review.')->withFinishReason(FinishReason::Stop),
    ]);

    $result = (new TeachersAid(new PrismChatDriver()))->respondTo(Message::user('Create a course.'));

    $this->assertTrue($result->completed);
    $this->assertSame('Ready for review.', $result->reply);
    $this->assertSame('stop', $result->finishReason);
    $this->assertSame(2, $result->steps);
    $this->assertSame(1, $result->plan->count());
    $this->assertSame(0, FakeCourse::query()->count());
});

test('an app driver that omits finish metadata keeps its exact serialized output', function (): void {
    $driver = new ScriptedDriver([
        new ChatResponse('', [new ToolCall('draft', 'propose_course', ['title' => 'Draft course', 'ref' => 'draft'])]),
        new ChatResponse('Ready for review.'),
    ]);

    $result = (new TeachersAid($driver))->respondTo(Message::user('Create a course.'));

    $this->assertSame('Ready for review.', $result->reply);
    $this->assertSame(2, $result->steps);
    $this->assertSame(1, $result->plan->count());
    $this->assertSame([
        'reply' => 'Ready for review.',
        'plan' => $result->plan->toArray(),
        'steps' => 2,
        'hit_step_limit' => false,
    ], $result->toArray());
});

test('an old stored reply without completion metadata remains completed', function (): void {
    $saved = [
        'reply' => 'A stored answer.',
        'plan' => ['operations' => [], 'summary' => [], 'count' => 0],
        'steps' => 1,
        'hit_step_limit' => false,
    ];
    // The existing constructor remains usable with the fields old hosts saved.
    $loaded = new TurnResult($saved['reply'], ChangePlan::fromArray($saved['plan']), $saved['steps'], $saved['hit_step_limit']);

    $this->assertTrue($loaded->completed);
    $this->assertNull($loaded->finishReason);
    $this->assertSame($saved, $loaded->toArray());
});
