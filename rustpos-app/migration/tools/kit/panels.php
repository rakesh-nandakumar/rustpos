<?php

/**
 * What Filament says about the panel, the example resource's pages and each kind of action, for
 * the tests of the kit's runtime: `php panels.php`. KIT_ROOT picks a work copy to write into.
 */

use App\Filament\Resources\DepartmentResource\Pages;
use App\Models\Department;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

require __DIR__.'/boot.php';

$point = __DIR__.'/../../../../point-filament';
$root = getenv('KIT_ROOT') ?: __DIR__.'/../../..';
$root = str_replace('\\', '/', realpath($root));
boot_kit($point);
config(['app.url' => 'http://localhost', 'app.name' => 'Laravel']);
URL::forceRootUrl('http://localhost');

$path = fn (?string $url): ?string => $url === null ? null : (parse_url($url, PHP_URL_PATH) ?: $url);
$icon = fn (mixed $icon): ?string => match (true) {
    $icon === null => null,
    $icon instanceof \Filament\Support\Icons\Heroicon => 'heroicon-'.$icon->value,
    $icon instanceof BackedEnum => $icon->value,
    default => (string) $icon,
};
$action = fn (Actions\Action $action): array => [
    'name' => $action->getName(),
    'label' => (string) $action->getLabel(),
    'color' => $action->getColor(),
    'icon' => $icon($action->getIcon()),
    'url' => $path($action->getUrl()),
    'keyBindings' => $action->getKeyBindings(),
    'submit' => $action->canSubmitForm() ? $action->getFormToSubmit() ?? $action->getName() : null,
    'script' => $action->getAlpineClickHandler(),
];
$entry = function (NavigationItem $item) use (&$entry, $icon, $path): array {
    return [
        'label' => $item->getLabel(),
        'icon' => $icon($item->getIcon()),
        'url' => $path($item->getUrl()),
        'badge' => $item->getBadge(),
        'badgeColor' => $item->getBadgeColor(),
        'badgeTooltip' => $item->getBadgeTooltip(),
        'children' => array_values(array_map($entry, collect($item->getChildItems())->all())),
    ];
};

$panel = as_admin(function () use ($action, $entry, $path): array {
    Filament::setCurrentPanel($panel = Filament::getPanel('app'));
    Filament::bootCurrentPanel();
    URL::defaults(['workspace' => 'vellix']);
    app(App\Services\CurrentContext::class)->setAllBranches();

    $page = function (string $class, array $parameters = []) use ($action, $path): array {
        $page = Livewire::test($class, $parameters)->instance();
        $actions = fn (array $actions): array => array_values(array_map($action, array_filter($actions, fn ($one) => $one->isVisible())));

        return [
            'title' => (string) $page->getTitle(),
            'heading' => (string) $page->getHeading(),
            'breadcrumbs' => collect($page->getBreadcrumbs())->map(fn ($label, $url) => ['label' => $label, 'url' => is_string($url) ? $path($url) : null])->values()->all(),
            'headerActions' => $actions($page->getCachedHeaderActions()),
            'formActions' => method_exists($page, 'getFormActions')
                ? $actions((new ReflectionMethod($page, 'getFormActions'))->invoke($page))
                : [],
        ];
    };

    return [
        'brand' => [
            'name' => (string) $panel->getBrandName(),
            'logo' => $path($panel->getBrandLogo()),
            'logoHeight' => $panel->getBrandLogoHeight(),
            'favicon' => $path($panel->getFavicon()),
        ],
        'css' => \Filament\Support\Facades\FilamentAsset::renderStyles(),
        'user' => [
            'name' => Filament::getUserName(auth()->user()),
            'avatar' => Filament::getUserAvatarUrl(auth()->user()),
            'menu' => array_values(array_map($action, $panel->getUserMenuItems())),
        ],
        'navigation' => array_values(array_map(fn (NavigationGroup $group): array => [
            'label' => $group->getLabel(),
            'icon' => $group->getIcon(),
            'collapsible' => $group->isCollapsible(),
            'items' => collect($group->getItems())->map($entry)->values()->all(),
        ], Filament::getNavigation())),
        'pages' => [
            'index' => $page(Pages\ListDepartments::class),
            'create' => $page(Pages\CreateDepartment::class),
            'edit' => $page(Pages\EditDepartment::class, ['record' => Department::query()->orderBy('id')->value('id')]),
        ],
    ];
});
@mkdir("{$root}/tests/panels", recursive: true);
write_fixture("{$root}/tests/panels/fixture.json", $panel);
echo "{$root}/tests/panels/fixture.json\n";
