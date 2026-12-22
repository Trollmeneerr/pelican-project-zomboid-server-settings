<?php

namespace ZomboidConfigManager\Support;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Illuminate\Support\HtmlString;

/**
 * Pelican's "button style" profile setting (on by default) turns every action into a bare icon, menu items included.
 * These helpers give the plugin's page buttons their labels back and draw "More" menus as roomy rows of icon + text.
 */
final class LabeledActions
{
    /**
     * @param  array<Action|ActionGroup>  $actions
     * @return array<Action|ActionGroup>
     */
    public static function header(array $actions): array
    {
        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                self::menu($action)->button();
            } elseif ($action instanceof Action) {
                $action->button()->hiddenLabel(false)->iconSize(IconSize::Medium);
            }
        }

        return $actions;
    }

    /**
     * Buttons on a table row or in a section header: always with their label, since a phone has no tooltips.
     *
     * @param  array<Action>  $actions
     * @return array<Action>
     */
    public static function row(array $actions): array
    {
        foreach ($actions as $action) {
            $action->button()->hiddenLabel(false)->iconSize(IconSize::Medium)->size(Size::Small);
        }

        return $actions;
    }

    /** Draws every item of a dropdown (nested sections too) as a labelled row with some breathing room. */
    public static function menu(ActionGroup $group): ActionGroup
    {
        $group->dropdownWidth(Width::ExtraSmall)->extraDropdownAttributes(['class' => 'labeled-menu'], merge: true);
        self::rows($group);

        return $group;
    }

    /** Menus narrow enough to stay on screen when their button sits halfway a phone's width. */
    public static function styles(): HtmlString
    {
        return new HtmlString('<style>.labeled-menu > .fi-dropdown-panel{width:13rem}</style>');
    }

    private static function rows(ActionGroup $group): void
    {
        foreach ($group->getActions() as $item) {
            if ($item instanceof ActionGroup) {
                $item->extraDropdownAttributes(['style' => 'padding:.375rem'], merge: true);
                self::rows($item);
            } else {
                $item->grouped()
                    ->hiddenLabel(false)
                    ->iconSize(IconSize::Medium)
                    ->extraAttributes(['style' => 'padding:.625rem .75rem;gap:.75rem;margin-block:.125rem'], merge: true);
            }
        }
    }
}
