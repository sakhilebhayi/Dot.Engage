<x-app-layout title="Profile and security">
    <div class="frame-narrow tap">
        <div class="page-head">
            <div>
                <h1>Profile and security</h1>
                <p class="lede">Your name and email, your password, two-step sign-in and the places you are signed in.</p>
            </div>
        </div>

        @if (Laravel\Fortify\Features::canUpdateProfileInformation())
            @livewire('profile.update-profile-information-form')
        @endif

        @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
            @livewire('profile.update-password-form')
        @endif

        @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
            @livewire('profile.two-factor-authentication-form')
        @endif

        @livewire('profile.logout-other-browser-sessions-form')

        <x-action-section>
            <x-slot name="title">{{ __('Your information') }}</x-slot>
            <x-slot name="description">{{ __('Download what Dot.Engage holds about you.') }}</x-slot>
            <x-slot name="content">
                <p class="prose-sm">{{ __('A file with your account, the engagements you take part in, what you wrote and your signatures. Documents other people added are not included. To have information removed, email privacy@infodot.co.za.') }}</p>
                <p style="margin-top:14px"><a class="btn btn-quiet" href="{{ route('user.data-export') }}"><span>{{ __('Download my information') }}</span></a></p>
            </x-slot>
        </x-action-section>

        @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
            @livewire('profile.delete-user-form')
        @endif
    </div>
</x-app-layout>
