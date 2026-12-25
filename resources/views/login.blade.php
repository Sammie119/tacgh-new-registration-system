<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <title>TAC-GH Registration | Login</title>
    <link rel="shortcut icon" href="{{ asset('assets/img/favicon.png') }}" type="image/ico">

    <link rel="stylesheet" href="{{ asset('dist/css/adminlte.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/bootstrap-icons/bootstrap-icons.css') }}"><!--end::Required Plugin(AdminLTE)--><!-- apexcharts -->
</head>
<style>
    .divider:after,.divider:before {
        content: "";
        flex: 1;
        height: 1px;
        background: #eee;
    }
    .h-custom {
        height: calc(100% - 73px);
    }
    @media (max-width: 450px) {
        .h-custom {
            height: 100%;
        }
    }

    #forgot-password {
        text-decoration: none;
    }

    #forgot-password:hover {
        text-decoration: underline;
    }

    .logo img {
        max-height: 50px;
        margin-right: 6px;
    }
</style>

<body style="background-color: #fbfcfc">
<main>
    <section class="vh-100">
        <div class="container-fluid h-custom">
            <div class="row d-flex justify-content-center align-items-center h-100">
                <div class="col-md-9 col-lg-6 col-xl-5">
                    @php
                        $image = \App\Models\Admin\Event::where('active_flag', 1)->first()?->flyer_path;
                    @endphp
                    @empty($image)
                        <img src="{{ asset('assets/img/tac-gh-logo.png') }}" class="rounded img-fluid img-thumbnail" alt="Sample image">
                    @else
                        <img src="{{ asset('storage/' . str_replace("public","", $image)) }}" class="rounded img-fluid img-thumbnail" alt="Sample image">
                    @endempty
                </div>
                <div class="col-md-8 col-lg-6 col-xl-4 offset-xl-1">

                    <x-notify-error :messages="$errors->all()" />
                    <x-notify-error :messages="Session::get('success')" :type="1"/>
                    <x-notify-error :messages="Session::get('error')" :type="2"/>

                    <form method="POST" action="{{ route('registrant_login') }}">
                        @csrf

                        <div class="d-flex justify-content-center py-4">
                            <a class="logo d-flex align-items-center w-auto">
                                <img src="{{ asset("assets/img/logo3.png") }}" alt="">
                            </a>
                        </div><!-- End Logo -->

                        <div class="divider d-flex align-items-center my-4">
                            <p class="text-center fw-bold mx-1 mb-0"><h3>Log In</h3></p>
                        </div>

                        <!-- Email input -->
                        <div data-mdb-input-init class="form-outline mb-4">
                            <input type="text" id="email" name="email" class="form-control" style="height: 3rem" placeholder="Enter your email/phone number" value="{{ old('email', session('new_token')['login'] ?? '') }}" @unless(session('new_token')) autofocus @endunless required/>
                            {{-- <label class="form-label" for="form3Example3">Email address</label> --}}
                        </div>

                        <!-- Password input -->
                        <div data-mdb-input-init class="form-outline mb-4 input-group">
                            <input type="password" id="password" name="password" class="form-control" style="height: 3rem" placeholder="Enter token" required/>
                            <button type="button" class="btn btn-outline-secondary password-toggle" data-target="password" aria-label="Show password" aria-pressed="false" style="height: 3rem; width: 3.25rem">
                                <i class="bi bi-eye"></i>
                            </button>
                            {{-- <label class="form-label" for="form3Example4">Password</label> --}}
                        </div>

                        <div class="text-center text-lg-start mt-4 pt-2">
                            <button  type="submit" data-mdb-button-init data-mdb-ripple-init class="btn btn-primary btn-block w-100 rounded-pill mb-4" style="padding-left: 2.5rem; padding-right: 2.5rem; font-weight: bolder; height: 3rem; font-size: 1.2rem">
                                {{ __('Log in') }}
                            </button>

                            <a href="/" class="text-body" style="margin-left: 38%;">{{ __('To Welcome Page') }}</a>
                        </div>

                    </form>
                </div>
            </div>
        </div>
    </section>
</main>
@include('partials.password-toggle')
@if(session('new_token'))
    @include('partials.new-token-modal', ['newToken' => session('new_token')])
@endif
</body>
</html>


