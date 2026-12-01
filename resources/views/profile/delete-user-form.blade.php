<x-action-section>
    <x-slot name="title">
        {{ __('Delete account') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Close your account for good.') }}
    </x-slot>

    <x-slot name="content">
        <p class="prose-sm danger-note">
            {{ __('Your account goes, and so does any business only you own (unless it holds signed agreements that must be kept). Engagements and agreements you worked on in other businesses stay with those businesses. Download your information first if you want a copy.') }}
        </p>

        <div class="page-actions" style="margin-top:16px">
            <x-danger-button wire:click="confirmUserDeletion" wire:loading.attr="disabled">
                {{ __('Delete account') }}
            </x-danger-button>
        </div>

        <x-dialog-modal wire:model.live="confirmingUserDeletion" maxWidth="md">
            <x-slot name="title">
                {{ __('Delete account') }}
            </x-slot>

            <x-slot name="content">
                {{ __('This closes your account and cannot be undone. Your work in other businesses stays with them. Enter your password to confirm.') }}

                <div class="field" x-data="{}" x-on:confirming-delete-user.window="setTimeout(() => $refs.password.focus(), 250)">
                    <label for="delete_password">{{ __('Password') }}</label>
                    <x-input id="delete_password" type="password"
                                autocomplete="current-password"
                                x-ref="password"
                                wire:model="password"
                                wire:keydown.enter="deleteUser" />

                    <x-input-error for="password" />
                    <x-input-error for="account" />
                    <x-input-error for="team" />
                </div>
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirmingUserDeletion')" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-secondary-button>

                <x-danger-button wire:click="deleteUser" wire:loading.attr="disabled">
                    {{ __('Delete account') }}
                </x-danger-button>
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
