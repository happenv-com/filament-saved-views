<?php

declare(strict_types=1);

use Happenv\FilamentSavedViews\Livewire\SavedViewsControl;
use Happenv\FilamentSavedViews\Models\SavedView;
use Happenv\FilamentSavedViews\Tests\Fixtures\SavedViewsStubResource;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;

function stagedView(string $label): SavedView
{
    return SavedView::query()->create([
        'user_id' => 7,
        'class' => SavedViewsStubResource::class,
        'label' => $label,
    ]);
}

function applyControl(): SavedViewsControl
{
    $control = new SavedViewsControl;
    $control->resourceClass = SavedViewsStubResource::class;
    $control->deferred = true;

    return $control;
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
});

it('commits the staged renames, visibility and deletions', function (): void {
    $renamed = stagedView('Old name');
    $hidden = stagedView('Hidden');
    $deleted = stagedView('Deleted');

    $control = applyControl();
    $control->draftLabels = [$renamed->id => 'New name', $deleted->id => 'Gone'];
    $control->draftVisible = [$hidden->id => false];
    $control->draftDeleted = [$deleted->id];
    $control->applySavedViews();

    expect($renamed->refresh()->label)->toBe('New name')
        ->and($hidden->refresh()->submenu_visible)->toBeFalse()
        ->and(SavedView::query()->whereKey($deleted->id)->exists())->toBeFalse();
});

it('runs no query for a staged id the user has no view for', function (): void {
    $view = stagedView('Mine');

    $updates = 0;
    DB::listen(function ($query) use (&$updates): void {
        $updates += (int) str_starts_with($query->sql, 'update');
    });

    $control = applyControl();
    $control->draftLabels = [$view->id => 'Renamed', 1001 => 'x', 1002 => 'x', 1003 => 'x'];
    $control->draftVisible = [$view->id => false, 1001 => false, 1002 => false];
    $control->applySavedViews();

    expect($updates)->toBe(2)
        ->and($view->refresh()->label)->toBe('Renamed');
});
