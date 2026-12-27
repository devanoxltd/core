<?php

declare(strict_types=1);

use Devanox\Core\Helpers\EnvEditor;
use Devanox\Core\Helpers\InstallerInfo;
use Illuminate\Support\Facades\File;
use Livewire\Attributes\Locked;
use Livewire\Component;

use function Devanox\Core\Helpers\isAppInstalled;

new class extends Component
{
    #[Locked]
    public string $activeStep = 'home';

    #[Locked]
    public ?string $nextStep = null;

    #[Locked]
    public array $steps = [];

    protected $listeners = [
        'stepReady' => 'setNextStep',
        'unsetNextStep' => 'unsetNextStep',
    ];

    public function mount(): void
    {
        abort_if(isAppInstalled(), 404);

        if (! File::exists(InstallerInfo::filePath())) {
            InstallerInfo::create(['version' => config('app.version')]);
            InstallerInfo::setStatus(InstallerInfo::NOT_STARTED);
        }

        $this->activeStep = match (InstallerInfo::getStatus()) {
            InstallerInfo::DB_CONFIGURED, InstallerInfo::MIGRATING => 'migrations',
            InstallerInfo::MIGRATED, InstallerInfo::ADMIN_CREATING => 'admin',
            InstallerInfo::ADMIN_CREATED, InstallerInfo::FINALIZING, InstallerInfo::COMPLETED => 'finish',
            default => 'home',
        };

        $this->steps = [
            'home' => __('core::install.steps.home.title'),
            'requirements' => __('core::install.steps.requirements.title'),
            'permissions' => __('core::install.steps.permissions.title'),
            'database' => __('core::install.steps.database.title'),
            'migrations' => __('core::install.steps.migrations.title'),
            'admin' => __('core::install.steps.admin.title'),
            'finish' => __('core::install.steps.finish.title'),
        ];

        $this->nextStep = $this->activeStep === 'home' ? 'requirements' : null;
    }

    public function setNextStep(string $step): void
    {
        $this->nextStep = $this->availableNextStep($step);
    }

    public function unsetNextStep(): void
    {
        $this->nextStep = null;
    }

    public function goToStep(string $step): void
    {
        $required = match ($step) {
            'requirements' => [InstallerInfo::NOT_STARTED, InstallerInfo::REQUIREMENTS_CHECKING, InstallerInfo::REQUIREMENTS_PASSED, InstallerInfo::PERMISSIONS_CHECKING, InstallerInfo::PERMISSIONS_PASSED, InstallerInfo::DB_CONFIGURING],
            'permissions' => [InstallerInfo::REQUIREMENTS_PASSED, InstallerInfo::PERMISSIONS_CHECKING, InstallerInfo::PERMISSIONS_PASSED, InstallerInfo::DB_CONFIGURING],
            'database' => [InstallerInfo::PERMISSIONS_PASSED, InstallerInfo::DB_CONFIGURING],
            'migrations' => [InstallerInfo::DB_CONFIGURED],
            'admin' => [InstallerInfo::MIGRATED],
            'finish' => [InstallerInfo::ADMIN_CREATED],
            default => [],
        };
        abort_unless($step === $this->availableNextStep($this->activeStep) && in_array(InstallerInfo::getStatus(), $required, true), 403);
        $this->activeStep = $step;
        $this->nextStep = null;
    }

    public function availableNextStep(string $step): int|string|null
    {
        $keys = array_keys($this->steps);
        $currentIndex = array_search($step, $keys, true);

        if ($currentIndex !== false && isset($keys[$currentIndex + 1])) {
            return $keys[$currentIndex + 1];
        }

        return null;
    }

    public function finish(): void
    {
        abort_unless($this->activeStep === 'finish' && in_array(InstallerInfo::getStatus(), [InstallerInfo::ADMIN_CREATED, InstallerInfo::FINALIZING, InstallerInfo::COMPLETED], true), 403);
        InstallerInfo::setStatus(InstallerInfo::FINALIZING);

        EnvEditor::insertMultiple([
            'SESSION_DRIVER' => 'database',
            'CACHE_STORE' => 'database',
            'QUEUE_CONNECTION' => 'database',
        ]);

        InstallerInfo::setStatus(InstallerInfo::COMPLETED);
        abort_if(File::put(storage_path('installed'), '') === false, 500);

        $this->redirectRoute('login', navigate: true);
    }
};
