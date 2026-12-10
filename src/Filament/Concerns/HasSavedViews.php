<?php

declare(strict_types=1);

namespace Happenv\FilamentSavedViews\Filament\Concerns;

use Filament\Navigation\NavigationItem;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Facades\FilamentView;
use Happenv\FilamentSavedViews\Models\SavedView;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use RuntimeException;

use function Filament\Support\original_request;

/**
 * Opt-in saved-views navigation for Filament list pages.
 *
 * The save / open / delete control itself is injected globally into every
 * resource list toolbar by the saved-views plugin; this trait only adds the
 * saved views as page sub-navigation items for pages that want to surface them
 * in their left rail.
 *
 * @mixin ListRecords
 */
trait HasSavedViews
{
    #[Url(as: 'savedView')]
    public ?string $savedView = null;

    /**
     * Slices whose unset value comes from the table rather than from being blank.
     *
     * @var list<string>
     */
    private const SAVED_VIEW_TABLE_DERIVED_SLICES = ['columns', 'per_page'];

    /**
     * Every slice {@see getCurrentTableStateForSavedView()} captures.
     *
     * @var list<string>
     */
    private const SAVED_VIEW_SLICES = ['filters', 'search', 'column_searches', 'sort', 'grouping', 'per_page', 'columns', 'columns_reordered'];

    /** Guard so a saved view's columns are restored only once per component load. */
    public bool $savedViewColumnsApplied = false;

    /**
     * The columns and page size the table opened with on this visit, before anybody touched it.
     *
     * Filament remembers both in the session (and a host may keep them longer), so a user who
     * switched a column on or picked a page size last week opens the list that way today. That is
     * their plain list, not an arrangement worth saving: {@see hasSavableTableState()} compares
     * these two slices against this, not against the table's own defaults. Null on a component
     * whose snapshot predates it, which falls back to those defaults.
     *
     * @var array{columns: list<array{name: mixed, toggled: bool, columns?: list<mixed>}>, per_page: int|string|null}|null
     */
    #[Locked]
    public ?array $savedViewOpeningLayout = null;

    /** Per-request memo for {@see getOpenSavedView()}; not part of the Livewire snapshot. */
    protected ?SavedView $cachedOpenSavedView = null;

    /** Per-request memo for {@see hasUnsavedSavedViewChanges()}. */
    protected ?bool $cachedHasUnsavedSavedViewChanges = null;

    /** Per-request memo for {@see hasSavableTableState()}. */
    protected ?bool $cachedHasSavableTableState = null;

    /**
     * @return array<NavigationItem>
     *
     * @throws RuntimeException
     */
    public function getSavedViewsNavigationItems(): array
    {
        $views = resolve(SavedView::class)::query()
            ->where('user_id', Auth::guard(config('filament-happenv-saved-views.guard'))->id())
            // @phpstan-ignore staticMethod.notFound
            ->where('class', static::getResource())
            ->where('submenu_visible', true)
            // @phpstan-ignore method.notFound
            ->ordered()
            ->orderBy('label')
            ->get();

        $items = [];

        foreach ($views as $view) {
            // activeWhen() replaces isActiveWhen() only since Filament 4.16.1 / 5.11.1, above the
            // floor composer.json supports; switch once the floor gets there.
            // @phpstan-ignore method.deprecated
            $items[] = NavigationItem::make($view->label)
                ->icon(config('filament-happenv-saved-views.icons.item'))
                ->url($this->getUrlForSavedView($view))
                // The page's #[Url] property, not original_request(): on a Livewire request (sort,
                // filter, paginate) Filament rebuilds that from the page path alone, without the
                // query string, and the open view lost its highlight on every table interaction.
                ->isActiveWhen(fn (): bool => (string) ($this->savedView ?? original_request()->query('savedView')) === (string) $view->id);
        }

        return $items;
    }

    /**
     * Re-render the page (and so the saved-views sub-navigation) when the
     * saved-views control commits a change. The empty body is intentional:
     * receiving the Livewire event triggers a re-render.
     */
    #[On('saved-views-updated')]
    public function refreshSavedViews(): void {}

    /**
     * Capture the current table state and persist it as a named view. Triggered
     * by the saved-views control via the `save-current-view` event; the page is
     * the only place with native access to the live filters/search/sort/columns.
     *
     * @throws RuntimeException
     */
    #[On('save-current-view')]
    public function saveCurrentView(string $label): void
    {
        $view = resolve(SavedView::class);
        // @phpstan-ignore staticMethod.notFound
        $view->class = static::getResource();
        $view->user_id = Auth::guard(config('filament-happenv-saved-views.guard'))->id();
        $view->label = $label;
        $view->saved_data = $this->getCurrentTableStateForSavedView();
        // Append the new view to the end of the user's list for this resource.
        $view->setHighestOrderNumber();
        $view->save();

        $url = $this->getUrlForSavedView($view);
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    /**
     * Write the current table state over the saved view the page is showing.
     *
     * A view is a named thing with an identity of its own, so it changes only when asked: arranging
     * columns while one is open does NOT touch it. This is the asking. Triggered by the
     * saved-views control, which is the only place that knows a view is open and offers the button.
     *
     * @throws RuntimeException
     */
    #[On('update-current-view')]
    public function updateCurrentView(): void
    {
        $view = $this->getOpenSavedView();

        if ($view === null) {
            return;
        }

        $view->saved_data = $this->getCurrentTableStateForSavedView();
        $view->save();

        $this->cachedOpenSavedView = $view;
        $this->cachedHasUnsavedSavedViewChanges = false;

        $url = $this->getUrlForSavedView($view);
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    /**
     * The id of the manager's modal / slide-over on this page.
     *
     * A host that hides the toolbar button (`savedViewManagerTriggerHidden()`) opens the manager
     * itself, with `$dispatch('open-modal', { id: <this> })`; asking the page keeps it from spelling
     * out an id the package owns.
     */
    public function getSavedViewManagerModalId(): string
    {
        return 'saved-views-control-' . $this->getId() . '.manager';
    }

    /**
     * Everything worth remembering about how this table looks right now.
     *
     * Shared by saving a new view and updating the open one, so the two can never drift into
     * capturing different things — the failure mode being a view that loses a slice on update.
     *
     * @return array<string, mixed>
     */
    public function getCurrentTableStateForSavedView(): array
    {
        return [
            'filters' => $this->tableFilters ?? [],
            'search' => (string) $this->tableSearch,
            'column_searches' => $this->tableColumnSearches,
            'sort' => $this->tableSort,
            'grouping' => $this->tableGrouping,
            // @phpstan-ignore method.notFound
            'per_page' => $this->getTableRecordsPerPage(),
            'columns' => $this->tableColumns,
            // @phpstan-ignore method.notFound
            'columns_reordered' => (bool) session()->get($this->getHasReorderedTableColumnsSessionKey(), false),
        ];
    }

    /**
     * Whether the table has been arranged away from the saved view it is showing.
     *
     * Drives both affordances that tell the user their work is not saved: the dot on the manager
     * trigger, and whether the "update this view" button is offered at all. False whenever no view
     * is open — there is nothing to be unsaved against.
     *
     * @throws RuntimeException
     */
    public function hasUnsavedSavedViewChanges(): bool
    {
        // Asked at least twice per render of the toolbar — once for the dot, once for the tooltip —
        // and again by the render hook for the update button.
        return $this->cachedHasUnsavedSavedViewChanges ??= $this->computeUnsavedSavedViewChanges();
    }

    /**
     * Whether the table is arranged in a way worth saving: anything that sets it apart from how the
     * list opens untouched — a filter away from its default, a search, a sort, a grouping, or a page
     * size or columns hidden, shown or moved since the list opened. A page size or column layout the
     * user picked on an earlier visit is remembered, so it is how their list opens, not a change.
     *
     * For a host that offers saving only when there is something to save (a "+" that would otherwise
     * capture the plain list). Not used by the toolbar button, which also opens the views
     * themselves and so is offered either way.
     */
    public function hasSavableTableState(): bool
    {
        return $this->cachedHasSavableTableState ??= $this->computeSavableTableState();
    }

    protected function computeSavableTableState(): bool
    {
        // Only what this package captures: a slice a host adds to the state (the tab a view was saved
        // on, say) qualifies a view, but does not make the plain list worth saving on its own.
        $state = array_intersect_key($this->getCurrentTableStateForSavedView(), array_flip(self::SAVED_VIEW_SLICES));

        $default = [
            'filters' => $this->getDefaultTableFilterStateForSavedView(),
            // Filament keeps the table's default sort out of `tableSort`; only a default GROUP is
            // written into `tableGrouping` when the table mounts.
            'grouping' => ($group = $this->getTable()->getDefaultGroup()) !== null
                ? "{$group->getId()}:{$this->getTable()->getDefaultGroupDirection()}"
                : null,
            // Remembered from an earlier visit, these two are how the list opens untouched: only a
            // change made since counts (see $savedViewOpeningLayout).
            'per_page' => $this->savedViewOpeningLayout !== null
                ? $this->savedViewOpeningLayout['per_page']
                : $this->getTable()->getDefaultPaginationPageOption(),
            'columns' => $this->savedViewOpeningLayout['columns']
                ?? self::savedViewColumnLayout($this->getDefaultTableColumnState()),
        ];

        $state['columns'] = self::savedViewColumnLayout(is_array($state['columns'] ?? null) ? $state['columns'] : []);
        // Whether the columns were ever dragged says nothing on its own: their order is compared.
        unset($state['columns_reordered']);

        if ((string) ($state['per_page'] ?? '') === (string) $default['per_page']) {
            unset($state['per_page']);
        }

        unset($default['per_page']);

        // Filters compare by their own rules, below; every other slice as a saved view does.
        if (self::comparableSavedViewFilterValue($state['filters'] ?? []) !== self::comparableSavedViewFilterValue($default['filters'])) {
            return true;
        }

        unset($state['filters'], $default['filters']);

        return self::comparableSavedViewState($state) !== self::comparableSavedViewState($default);
    }

    /**
     * A filter value reduced to what it selects.
     *
     * Unlike {@see comparableSavedViewValue()}, `false` is kept: a ternary filter at `default(false)`
     * and the same filter cleared list different records. And a scalar is its text: filling a form
     * with `default(1)` gives `1` (a ternary's `false` gives `0`), while the same selection restored
     * from a URL is `'1'` (`'0'`).
     */
    protected static function comparableSavedViewFilterValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_filter(
                array_map(self::comparableSavedViewFilterValue(...), $value),
                static fn (mixed $item): bool => $item !== null,
            );

            if ($value === []) {
                return null;
            }

            ksort($value);

            return $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return ($value === null || $value === '') ? null : $value;
    }

    /**
     * What the filter form holds before anybody touches it — every filter at its `default()`.
     *
     * Filament has no reader for that, only `fill()`; so the form is filled with its defaults, read,
     * and the component's filter state put back.
     *
     * @return array<string, mixed>
     */
    protected function getDefaultTableFilterStateForSavedView(): array
    {
        $filters = $this->tableFilters;
        $deferredFilters = $this->tableDeferredFilters;

        try {
            $this->getTableFiltersForm()->fill();

            return ($this->getTable()->hasDeferredFilters() ? $this->tableDeferredFilters : $this->tableFilters) ?? [];
        } finally {
            $this->tableFilters = $filters;
            $this->tableDeferredFilters = $deferredFilters;
        }
    }

    /**
     * The columns as the user arranged them — which are shown, in what order — without the labels
     * and flags the column manager carries alongside.
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @return list<array{name: mixed, toggled: bool, columns?: list<mixed>}>
     */
    protected static function savedViewColumnLayout(array $columns): array
    {
        return array_values(array_map(static fn (array $column): array => [
            'name' => $column['name'] ?? null,
            'toggled' => (bool) ($column['isToggled'] ?? true),
            ...(is_array($column['columns'] ?? null) ? ['columns' => self::savedViewColumnLayout($column['columns'])] : []),
        ], $columns));
    }

    /**
     * @throws RuntimeException
     */
    protected function computeUnsavedSavedViewChanges(): bool
    {
        $stored = $this->getOpenSavedView()?->saved_data;

        if ($stored === null) {
            return false;
        }

        $current = $this->getCurrentTableStateForSavedView();

        if (array_key_exists('perPage', $stored) && ! array_key_exists('per_page', $stored)) {
            $stored['per_page'] = $stored['perPage'];
        }

        unset($stored['perPage']);

        // Two slices have no meaningful "empty": their unset value is whatever the table itself
        // produces — every column, and the page size it was configured with. A view that never
        // recorded one of them is not out of date on it, it simply says nothing about it. For
        // every other slice, absent and empty do mean the same thing, so those still compare.
        foreach (self::SAVED_VIEW_TABLE_DERIVED_SLICES as $slice) {
            if (! array_key_exists($slice, $stored)) {
                unset($current[$slice]);
            }
        }

        return self::comparableSavedViewState($stored) !== self::comparableSavedViewState($current);
    }

    /**
     * Reduce a saved-view payload to something two versions of it can be compared by.
     *
     * Three differences would otherwise read as edits the user never made:
     *
     *  - key ORDER, because the stored copy has been through `json`/`jsonb`, which does not keep it;
     *  - a MISSING slice versus an empty one, because older views simply did not record everything;
     *  - the several spellings of "nothing" — `null`, `''`, `[]`, `false`, and a filter form that
     *    Filament has filled with an entry per filter holding null values, which is what an
     *    untouched filter form actually looks like.
     *
     * All of them collapse to `null`, so only real differences survive.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected static function comparableSavedViewState(array $state): array
    {
        $state = array_map(self::comparableSavedViewValue(...), $state);
        $state = array_filter($state, static fn (mixed $value): bool => $value !== null);

        ksort($state);

        return $state;
    }

    protected static function comparableSavedViewValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            // `false` counts as nothing here: a view that never recorded the reorder flag and one
            // that recorded it as false describe the same table.
            return ($value === false || blank($value)) ? null : $value;
        }

        $value = array_map(self::comparableSavedViewValue(...), $value);

        if (array_filter($value, static fn (mixed $item): bool => $item !== null) === []) {
            return null;
        }

        ksort($value);

        return $value;
    }

    /**
     * The saved view this page is showing, if any — scoped to its owner, so a guessed id in the
     * query string cannot reach somebody else's view.
     *
     * @throws RuntimeException
     */
    protected function getOpenSavedView(): ?SavedView
    {
        $savedViewId = $this->savedView ?? request()->query('savedView');

        if (blank($savedViewId)) {
            return null;
        }

        // Memoised: the dirty check runs on every render of the toolbar, and without this each one
        // would be another query for a row that cannot change mid-request.
        return $this->cachedOpenSavedView ??= resolve(SavedView::class)::query()
            ->where('user_id', Auth::guard(config('filament-happenv-saved-views.guard'))->id())
            ->whereKey($savedViewId)
            ->first();
    }

    /**
     * Restore toggled columns when a saved view is opened. Filters/search/sort
     * come back via the URL natively; columns are session-based, so apply them
     * explicitly. Runs in the `booted` hook (after the table is initialised) and
     * only once per component load (the guard survives Livewire round-trips).
     *
     * @throws RuntimeException
     */
    public function bootedHasSavedViews(): void
    {
        if ($this->savedViewColumnsApplied) {
            return;
        }

        $this->savedViewColumnsApplied = true;

        $data = $this->getOpenSavedView()?->saved_data ?? [];

        $columns = $data['columns'] ?? null;

        if (is_array($columns) && $columns !== []) {
            // The reorder flag has to travel WITH the columns, not after them:
            // applyTableColumnManager() branches on it to decide whether to sync the saved order
            // or fall back to the table's declared order. Restoring the columns without it turns
            // a hand-ordered view back into the default order.
            // @phpstan-ignore method.notFound
            $this->applyTableColumnManager($columns, (bool) ($data['columns_reordered'] ?? false));
        }

        // Everything below is session-based rather than URL-synced, so it has to be restored by
        // hand — unlike filters, search, sort and grouping, which travel in the view's URL.
        $perPage = $data['per_page'] ?? $data['perPage'] ?? null;

        if ($perPage !== null) {
            $this->tableRecordsPerPage = $perPage;
        }

        $columnSearches = $data['column_searches'] ?? null;

        if (is_array($columnSearches) && $columnSearches !== []) {
            $this->tableColumnSearches = $columnSearches;

            // bootedInteractsWithTable() has already written the session from the pre-restore
            // value, so without this the session and the component disagree from here on.
            // @phpstan-ignore method.notFound
            if ($this->getTable()->persistsColumnSearchesInSession()) {
                // @phpstan-ignore method.notFound
                session()->put($this->getTableColumnSearchesSessionKey(), $columnSearches);
            }
        }

        // After the open view has had its say: the view is how this visit opened.
        $this->savedViewOpeningLayout = [
            'columns' => self::savedViewColumnLayout($this->tableColumns),
            // @phpstan-ignore method.notFound
            'per_page' => $this->getTableRecordsPerPage(),
        ];
    }

    /**
     * @throws RuntimeException
     */
    public function getUrlForSavedView(SavedView $view): string
    {
        $resource = static::getResource();
        $data = $view->saved_data ?? [];

        return $resource::getUrl('index') . '?' . \http_build_query(array_filter([
            'filters' => $data['filters'] ?? [],
            'search' => $data['search'] ?? null,
            'sort' => $data['sort'] ?? null,
            'grouping' => $data['grouping'] ?? null,
            'savedView' => $view->id,
        ], static fn ($value): bool => ! in_array($value, [null, '', []], true)));
    }
}
