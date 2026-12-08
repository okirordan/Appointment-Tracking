<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * An optional picture for a dashboard hero (Settings → Dashboard pictures).
 * Without one, the hero shows its built-in line-art drawing.
 */
class DashboardImage extends BrandingImage
{
    /** Dashboards whose hero can show a picture, with their Settings labels. */
    public const DASHBOARDS = [
        'secretary-office' => 'Secretary Office',
        'officer' => 'My Dashboard',
        'admin' => 'Admin Dashboard',
        'department' => 'Department Work',
        'executive' => 'Executive Dashboard',
    ];

    private function __construct(private string $dashboard) {}

    public static function for(string $dashboard): self
    {
        if (! array_key_exists($dashboard, self::DASHBOARDS)) {
            throw new InvalidArgumentException("Unknown dashboard [{$dashboard}].");
        }

        return new self($dashboard);
    }

    /**
     * The current picture URL for every dashboard (null keeps the drawing).
     *
     * @return array<string, string|null>
     */
    public static function urls(): array
    {
        return collect(self::DASHBOARDS)->map(fn ($label, string $key) => self::for($key)->url())->all();
    }

    public function label(): string
    {
        return self::DASHBOARDS[$this->dashboard];
    }

    protected function settingKey(): string
    {
        return 'dashboard_image_path.'.$this->dashboard;
    }

    protected function routeName(): string
    {
        return 'branding.dashboard-image';
    }

    protected function routeParameters(): array
    {
        return ['dashboard' => $this->dashboard];
    }
}
