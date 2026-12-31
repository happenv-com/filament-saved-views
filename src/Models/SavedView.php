<?php

declare(strict_types=1);

namespace Happenv\FilamentSavedViews\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Override;
use Spatie\EloquentSortable\Sortable;
use Spatie\EloquentSortable\SortableTrait;

/**
 * @property int|string $id
 * @property int|string|null $user_id
 * @property string|null $label
 * @property string|null $class
 * @property array<string, mixed>|null $saved_data
 * @property int $sort_order
 * @property bool $submenu_visible
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SavedView extends Model implements Sortable
{
    use SortableTrait;

    protected $guarded = [];

    /**
     * eloquent-sortable configuration. Ordering uses the `sort_order` column.
     * `sort_when_creating` is off so an explicitly-set order is never overwritten;
     * new views are appended on demand via {@see setHighestOrderNumber()}.
     *
     * @var array<string, mixed>
     */
    public array $sortable = [
        'order_column_name' => 'sort_order',
        'sort_when_creating' => false,
    ];

    #[Override]
    public function getTable(): string
    {
        return $this->table ?? config('filament-happenv-saved-views.table', 'saved_views');
    }

    /**
     * Order is scoped per owner + resource, so a new view is appended to the end
     * of its own (user, class) group rather than the whole table.
     *
     * @return Builder<static>
     */
    public function buildSortQuery(): Builder
    {
        return static::query()
            ->where('user_id', $this->user_id)
            ->where('class', $this->class);
    }

    /**
     * Binding by id finds only the signed-in user's own views, like every other lookup in the
     * package; any other id answers as one that does not exist. A host that shares views between
     * users overrides this in its own model. Filament resources do not come this way: they use
     * {@see resolveRouteBindingQuery()} with the resource's own query.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Model|null
     */
    #[Override]
    public function resolveRouteBinding($value, $field = null)
    {
        $ownViews = $this->newQuery()
            ->where('user_id', Auth::guard(config('filament-happenv-saved-views.guard'))->id());

        return $this->resolveRouteBindingQuery($ownViews, $value, $field)->first();
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'saved_data' => 'array',
            'sort_order' => 'integer',
            'submenu_visible' => 'boolean',
        ];
    }
}
