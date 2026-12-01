@extends('layouts.auth')

@section('title', 'Lupa Password')

@section('content')
    <div class="auth-heading">
        <span class="eyebrow">LUPA PASSWORD</span>
        <h1>Atur ulang password</h1>
        <p>Masukkan email akun Anda. Kami akan mengirim link untuk membuat password baru.</p>
    </div>
    <form class="auth-form" method="POST" action="{{ route('password.email') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required autofocus>
        @error('email')<small class="auth-error">{{ $message }}</small>@enderror
        <button class="button button-primary auth-submit" type="submit">Kirim Link Reset</button>
    </form>
    <p class="auth-switch">Ingat password Anda? <a href="{{ route('login') }}">Kembali ke halaman masuk</a></p>
@endsection
