<?php

declare(strict_types=1);

use Happenv\FilamentSavedViews\Livewire\SavedViewsControl;
use Happenv\FilamentSavedViews\Models\SavedView;
use Happenv\FilamentSavedViews\Tests\Fixtures\SavedViewsStubResource;
use Illuminate\Auth\GenericUser;

function reorderableView(int $userId, int $sortOrder, string $class = SavedViewsStubResource::class): SavedView
{
    return SavedView::query()->create([
        'user_id' => $userId,
        'class' => $class,
        'label' => "View {$sortOrder}",
        'sort_order' => $sortOrder,
    ]);
}

function reorderControl(bool $deferred): SavedViewsControl
{
    $control = new SavedViewsControl;
    $control->resourceClass = SavedViewsStubResource::class;
    $control->deferred = $deferred;

    return $control;
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
});

it('writes the order of own views', function (bool $deferred): void {
    $first = reorderableView(7, 0);
    $second = reorderableView(7, 1);

    $control = reorderControl($deferred);
    $control->reorderViews([(string) $second->id, (string) $first->id]);

    if ($deferred) {
        $control->applySavedViews();
    }

    expect($second->refresh()->sort_order)->toBe(0)
        ->and($first->refresh()->sort_order)->toBe(1);
})->with(['immediate' => false, 'deferred' => true]);

it('leaves views outside the control in their place', function (bool $deferred): void {
    $own = reorderableView(7, 3);
    $someoneElses = reorderableView(99, 5);
    $otherResource = reorderableView(7, 6, 'App\\Resources\\OrderResource');

    $control = reorderControl($deferred);
    $control->reorderViews([$someoneElses->id, $otherResource->id, $own->id]);

    if ($deferred) {
        $control->applySavedViews();
    }

    expect($someoneElses->refresh()->sort_order)->toBe(5)
        ->and($otherResource->refresh()->sort_order)->toBe(6)
        ->and($own->refresh()->sort_order)->toBe(0);
})->with(['immediate' => false, 'deferred' => true]);
