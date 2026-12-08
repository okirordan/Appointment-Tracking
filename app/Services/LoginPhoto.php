<?php

namespace App\Services;

/** The optional photo shown beside the sign-in form (Settings → Login page). */
class LoginPhoto extends BrandingImage
{
    public const SETTING = 'login_photo_path';

    protected function settingKey(): string
    {
        return self::SETTING;
    }

    protected function routeName(): string
    {
        return 'branding.login-photo';
    }
}
