<?php

namespace LaveroAdmin\Admin\Media;

use Illuminate\Support\ServiceProvider;

class MediaServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the Media Manager extension services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'lavero-admin-media');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'lavero-admin-media');

        $this->registerPublishing();

        MediaManager::boot();
    }

    /**
     * Register publishable resources for safe customization.
     *
     * @return void
     */
    protected function registerPublishing()
    {
        $langPath = function_exists('lang_path')
            ? lang_path('vendor/lavero-admin-media')
            : resource_path('lang/vendor/lavero-admin-media');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/lavero-admin-media'),
        ], 'lavero-admin-media-manager-views');

        $this->publishes([
            __DIR__.'/../resources/lang' => $langPath,
        ], 'lavero-admin-media-manager-lang');
    }
}
