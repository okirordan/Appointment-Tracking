<?php

namespace App\Services;

/** The optional background image of the home page hero (Settings → Home page). */
class HeroImage extends BrandingImage
{
    public const SETTING = 'home_hero_image_path';

    protected function settingKey(): string
    {
        return self::SETTING;
    }

    protected function routeName(): string
    {
        return 'branding.hero-image';
    }
}
