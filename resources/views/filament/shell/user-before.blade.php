{{-- Topbar end (analytics Header.jsx): theme toggle, divider, user name + email beside the avatar menu --}}
@php($user = filament()->auth()->user())
<div class="flex items-center gap-2">
    @include('filament.shell.theme-toggle')
    <span class="an-divider"></span>
    <div class="an-user hidden sm:flex">
        <span class="an-user-name">{{ filament()->getUserName($user) }}</span>
        @if (filled($user->email ?? null))
            <span class="an-user-mail" dir="ltr">{{ $user->email }}</span>
        @endif
    </div>
</div>
