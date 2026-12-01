@extends('layouts.auth')

@section('title', 'Buat Password Baru')

@section('content')
    <div class="auth-heading">
        <span class="eyebrow">LUPA PASSWORD</span>
        <h1>Buat password baru</h1>
        <p>Password baru minimal 8 karakter.</p>
    </div>
    <form class="auth-form" method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email', $email) }}" autocomplete="email" required>
        @error('email')<small class="auth-error">{{ $message }}</small>@enderror
        <label for="password">Password baru</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required autofocus>
        @error('password')<small class="auth-error">{{ $message }}</small>@enderror
        <label for="password_confirmation">Konfirmasi password baru</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required>
        <button class="button button-primary auth-submit" type="submit">Simpan Password Baru</button>
    </form>
@endsection
