<?php

declare(strict_types=1);

namespace Igniter\Pages\Models;

use Igniter\Flame\Database\Builder;
use Igniter\Flame\Database\Model;
use Igniter\Flame\Database\Traits\HasPermalink;
use Igniter\Flame\Database\Traits\Sortable;
use Igniter\Main\Classes\ThemeManager;
use Igniter\Main\Template\Layout;
use Igniter\System\Models\Concerns\Switchable;
use Igniter\System\Models\Language;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Stevebauman\Purify\Facades\Purify;

/**
 * Pages Model Class
 *
 * @property int $page_id
 * @property null|int $language_id
 * @property string $title
 * @property string $content
 * @property string $editor
 * @property array|null $sections
 * @property string|null $meta_description
 * @property string|null $meta_keywords
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property bool $status
 * @property string|null $permalink_slug
 * @property string|null $layout
 * @property array|null $metadata
 * @property int|null $priority
 * @method static Builder<static>|Page query()
 * @method static Builder<static>|Page whereIsEnabled()
 * @method static Builder<static>|Page whereSlug(?string $slug)
 * @mixin Model
 */
#[Unguarded]
#[Table(name: 'pages', key: 'page_id')]
class Page extends Model
{
    public const string EDITOR_CONTENT = 'content';

    public const string EDITOR_BUILDER = 'builder';

    /** Page code used for static pages in the page builder. */
    public const string BUILDER_PAGE_CODE = 'static';

    use HasPermalink;
    use Sortable;
    use Switchable;

    public const string SORT_ORDER = 'priority';

    public $timestamps = true;

    public $relation = [
        'belongsTo' => [
            'language' => Language::class,
        ],
    ];

    protected $permalinkable = [
        'permalink_slug' => [
            'source' => 'title',
        ],
    ];

    /** Request attribute holding the enabled pages loaded during this request. */
    protected const string PAGES_ATTRIBUTE = 'igniter.pages.enabledPages';

    public static function getDropdownOptions()
    {
        return static::whereIsEnabled()->dropdown('title');
    }

    /**
     * The enabled pages, loaded once per request. Kept on the request: a static would serve
     * one request's pages to every later request in long-running workers such as Octane.
     */
    public static function loadPages(): Collection
    {
        $attributes = request()->attributes;
        if (!$attributes->has(self::PAGES_ATTRIBUTE)) {
            $attributes->set(self::PAGES_ATTRIBUTE, static::whereIsEnabled()->orderBy('title')->get());
        }

        return $attributes->get(self::PAGES_ATTRIBUTE);
    }

    public static function clearInternalCache(): void
    {
        request()->attributes->remove(self::PAGES_ATTRIBUTE);
    }

    public function getLayoutOptions()
    {
        $result = [];
        $theme = resolve(ThemeManager::class)->getActiveTheme();
        $layouts = Layout::listInTheme($theme, true);
        foreach ($layouts as $layout) {
            $baseName = $layout->getBaseFileName();
            $result[$baseName] = strlen((string)$layout->description) !== 0 ? $layout->description : $baseName;
        }

        return $result;
    }

    public function getLayoutObject()
    {
        if (!$layoutId = $this->layout) {
            $layouts = $this->getLayoutOptions();
            $layoutId = count($layouts) > 0 ? array_keys($layouts)[0] : null;
        }

        if (!$layoutId) {
            return null;
        }

        $themeCode = resolve(ThemeManager::class)->getActiveThemeCode();
        if (!$layout = Layout::load($themeCode, $layoutId)) {
            return null;
        }

        return $layout;
    }

    public function getEditorOptions(): array
    {
        return [
            self::EDITOR_CONTENT => 'lang:igniter.pages::default.text_editor_content',
            self::EDITOR_BUILDER => 'lang:igniter.pages::default.text_editor_builder',
        ];
    }

    /**
     * Whether the page is built with page builder sections instead of content.
     */
    public function usesPageBuilder(): bool
    {
        return $this->editor === self::EDITOR_BUILDER;
    }

    public function getContentAttribute($value): string
    {
        return html_entity_decode(Purify::clean((string)$value));
    }

    public function setContentAttribute($value): void
    {
        $this->attributes['content'] = Purify::clean((string)$value);
    }

    protected function casts(): array
    {
        return [
            'language_id' => 'integer',
            'metadata' => 'json',
            'sections' => 'array',
            'status' => 'boolean',
        ];
    }
}
