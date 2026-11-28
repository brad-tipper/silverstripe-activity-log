<?php

namespace BradTipper\ActivityLog\Admin;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig;

/**
 * Read-only CMS section. Each configured view is a tab with its own GridField.
 */
class ActivityLogAdmin extends ModelAdmin
{
    private static string $url_segment = 'activity-log';

    private static string $menu_title = 'Activity log';

    private static array $managed_models = [
        ActivityLogEntry::class,
    ];

    public $showImportForm = false;

    public function getManagedModels()
    {
        $models = [];
        foreach ($this->views() as $key => $view) {
            $models[$key] = [
                'dataClass' => ActivityLogEntry::class,
                'title' => $view['title'] ?? ucfirst($key),
            ];
        }
        return $models;
    }

    public function getList()
    {
        $view = $this->currentView();
        $list = ActivityLogEntry::get();
        if (!empty($view['filters'])) {
            $list = $list->filter($view['filters']);
        }
        if (!empty($view['sort'])) {
            $list = $list->sort($view['sort']);
        }
        $this->extend('updateList', $list);

        return $list;
    }

    public function getExportFields()
    {
        return ActivityLogGrid::exportColumns();
    }

    protected function getGridFieldConfig(): GridFieldConfig
    {
        $config = ActivityLogGrid::config($this->config()->get('page_length'));

        if ($export = ActivityLogGrid::exportButton()) {
            $config->addComponent($export);
        }

        $this->extend('updateGridFieldConfig', $config);

        return $config;
    }

    protected function getGridField(): GridField
    {
        $grid = parent::getGridField();
        ActivityLogGrid::apply(
            $grid,
            ActivityLogGrid::columns($this->currentView()['columns'] ?? null),
            $this->getExportFields()
        );

        return $grid;
    }

    private function views(): array
    {
        $views = array_filter($this->config()->get('views') ?? [], 'is_array');
        // ModelAdmin needs at least one tab
        return $views ?: ['all' => ['title' => 'All activity']];
    }

    private function currentView(): array
    {
        return $this->views()[$this->modelTab] ?? [];
    }
}
