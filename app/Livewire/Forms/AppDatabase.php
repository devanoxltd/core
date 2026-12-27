<?php

declare(strict_types=1);

namespace Devanox\Core\Livewire\Forms;

use Livewire\Form;

final class AppDatabase extends Form
{
    public string $appUrl = '';

    public string $host = '';

    public string $port = '';

    public string $database = '';

    public string $dbUsername = '';

    public string $dbPassword = '';

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'appUrl' => 'required|string|not_regex:/[\x00\r\n]/',
            'host' => 'required|string|not_regex:/[;\x00\r\n]/',
            'port' => 'required|integer|between:1,65535',
            'database' => 'required|string|not_regex:/[;\x00\r\n]/',
            'dbUsername' => 'required|string|not_regex:/[\x00\r\n]/',
            'dbPassword' => 'nullable|string|not_regex:/[\x00\r\n]/',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        return [
            'appUrl' => __('core::install.steps.database.form.app_url'),
            'host' => __('core::install.steps.database.form.host'),
            'port' => __('core::install.steps.database.form.port'),
            'database' => __('core::install.steps.database.form.database'),
            'dbUsername' => __('core::install.steps.database.form.db_username'),
            'dbPassword' => __('core::install.steps.database.form.db_password'),
        ];
    }
}
