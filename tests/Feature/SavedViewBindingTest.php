<?php

declare(strict_types=1);

use Happenv\FilamentSavedViews\Livewire\SavedViewsControl;
use Happenv\FilamentSavedViews\Models\SavedView;
use Happenv\FilamentSavedViews\Tests\Fixtures\SavedViewsListComponent;
use Happenv\FilamentSavedViews\Tests\Fixtures\SavedViewsStubResource;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Component;

use function Livewire\wrap;

function bindableView(int $userId): SavedView
{
    return SavedView::query()->create([
        'user_id' => $userId,
        'class' => SavedViewsStubResource::class,
        'label' => 'View',
        'saved_data' => ['search' => 'ada'],
    ]);
}

/** The manager and the list page: the two components with a public method that takes a view. */
dataset('methods taking a view', [
    'manager' => [
        function (): Component {
            $control = new SavedViewsControl;
            $control->resourceClass = SavedViewsStubResource::class;

            return $control;
        },
        'urlFor',
    ],
    'list page' => [fn (): Component => new SavedViewsListComponent, 'getUrlForSavedView'],
]);

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
});

it('binds an own view', function (Closure $component, string $method): void {
    $view = bindableView(7);

    expect(wrap($component())->{$method}($view->id))->toBe("/stub/index?search=ada&savedView={$view->id}");
})->with('methods taking a view');

it('does not find a view of another user', function (Closure $component, string $method): void {
    $view = bindableView(99);

    expect(fn (): mixed => wrap($component())->{$method}($view->id))->toThrow(ModelNotFoundException::class);
})->with('methods taking a view');

it('still builds the url of any view the host passes in', function (): void {
    $view = bindableView(99);

    expect((new SavedViewsListComponent)->getUrlForSavedView($view))->toBe("/stub/index?search=ada&savedView={$view->id}");
});
