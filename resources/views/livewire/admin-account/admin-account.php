<?php

declare(strict_types=1);

use Devanox\Core\Helpers\InstallerInfo;
use Devanox\Core\Livewire\Forms\UserAccount;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Config;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public UserAccount $userAccount;

    #[Locked]
    public bool $isCreated = false;

    public function mount(): void
    {
        abort_unless(in_array(InstallerInfo::getStatus(), [InstallerInfo::MIGRATED, InstallerInfo::ADMIN_CREATING, InstallerInfo::ADMIN_CREATED], true), 403);
        $isAlreadyCreated = InstallerInfo::getStatus() === InstallerInfo::ADMIN_CREATED;

        $this->userAccount->username = 'admin';
        $this->userAccount->email = 'admin@' . request()->host();

        /** @var class-string<User> $userClass */
        $userClass = Config::get('auth.providers.users.model', User::class);

        if ($user = $userClass::query()->first()) {
            $this->userAccount->email = $user->email;

            if ($isAlreadyCreated) {
                $this->isCreated = true;
                $this->dispatch('stepReady', step: 'admin')->to('core::install');

                return;
            }

            // A seeded user (e.g. test@example.com) can be edited and used as the admin account.
            $this->userAccount->userId = $user->getKey();
            $this->userAccount->username = (string) $user->getAttribute('name');
        }

        InstallerInfo::setStatus(InstallerInfo::ADMIN_CREATING);
    }

    public function submit(): void
    {
        abort_unless(InstallerInfo::getStatus() === InstallerInfo::ADMIN_CREATING, 403);
        $this->userAccount->save();
        $this->userAccount->reset('password', 'passwordConfirmation');
        $this->dispatch('stepReady', step: 'admin')->to('core::install');
        $this->isCreated = true;
        InstallerInfo::setStatus(InstallerInfo::ADMIN_CREATED);
    }
};
