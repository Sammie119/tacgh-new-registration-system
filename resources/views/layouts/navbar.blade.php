<!-- ======= Header ======= -->
<header id="header" class="header fixed-top d-flex align-items-center">

    <div class="d-flex align-items-center justify-content-between">
        <a href="{{ route('dashboard') }}" class="logo d-flex align-items-center">
            <img src="{{ asset("assets/img/logo5.png") }}" alt="">
{{--            <span class="d-none d-lg-block">NiceAdmin</span>--}}
        </a>
        <i class="bi bi-list toggle-sidebar-btn"></i>
    </div><!-- End Logo -->

    @if($canSearchRegistrants)
        <div class="search-bar">
            <form class="search-form d-flex align-items-center" method="GET" action="{{ route('all_registrant') }}">
                <input type="text" name="search" placeholder="Search registrants by name or reg. no." title="Search registrants" value="{{ request()->routeIs('all_registrant') ? request('search') : '' }}">
                <button type="submit" title="Search"><i class="bi bi-search"></i></button>
            </form>
        </div><!-- End Search Bar -->
    @endif

    <nav class="header-nav ms-auto">
        <ul class="d-flex align-items-center">

            @if($canSearchRegistrants)
                <li class="nav-item d-block d-lg-none">
                    <a class="nav-link nav-icon search-bar-toggle " href="#">
                        <i class="bi bi-search"></i>
                    </a>
                </li><!-- End Search Icon-->
            @endif

            @if($readOnly)
                <li class="nav-item pe-2">
                    <span class="badge rounded-pill bg-secondary py-2 px-3" title="You can view pages but not change anything. Ask a System Admin for write access.">
                        <i class="bi bi-eye"></i> Read-only
                    </span>
                </li>
            @endif

            {{-- Active event: every page works on this event. --}}
            <li class="nav-item dropdown pe-2" id="activeEventNav">
                <a class="nav-link d-flex align-items-center gap-1 {{ $switchableEvents->isNotEmpty() ? 'dropdown-toggle' : '' }}" href="#"
                   @if($switchableEvents->isNotEmpty()) data-bs-toggle="dropdown" @endif
                   title="Active event">
                    <span class="badge rounded-pill {{ $activeEvent ? 'bg-primary' : 'bg-danger' }} d-inline-flex align-items-center gap-1 py-2 px-3">
                        <i class="bi bi-calendar-event"></i>
                        <span class="text-truncate" style="max-width: 32vw">
                            {{ $activeEvent->name ?? 'No event selected' }}@if($activeVenue)<span class="d-none d-md-inline"> · {{ $activeVenue->name }}</span>@endif
                        </span>
                    </span>
                </a>
                @if($switchableEvents->isNotEmpty())
                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                        <li class="dropdown-header">Switch active event</li>
                        @foreach($switchableEvents as $event)
                            <li>
                                @if($activeEvent && (int) $event->id === (int) $activeEvent->id)
                                    <span class="dropdown-item d-flex align-items-center active">
                                        <i class="bi bi-check2-circle"></i><span>{{ $event->name }}</span>
                                    </span>
                                @else
                                    <form method="POST" action="{{ route('event.switch') }}">
                                        @csrf
                                        <input type="hidden" name="event_id" value="{{ $event->id }}">
                                        <button type="submit" class="dropdown-item d-flex align-items-center">
                                            <i class="bi bi-arrow-repeat"></i><span>{{ $event->name }}</span>
                                        </button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                        <li><hr class="dropdown-divider"></li>
                        @if(auth()->user()->hasRole(\App\Enums\RolesEnum::SYSTEMADMIN->value))
                        <li><a class="dropdown-item d-flex align-items-center" href="{{ route('events') }}"><i class="bi bi-gear"></i><span>Manage events</span></a></li>
                        @endif
                    </ul>
                @endif
            </li><!-- End Active Event -->

            <li class="nav-item dropdown pe-3">

                <a class="nav-link nav-profile d-flex align-items-center pe-0" href="#" data-bs-toggle="dropdown">
                    <img src="{{ asset("assets/img/profile-img.png") }}" alt="Profile" class="rounded-circle">
                    <span class="d-none d-md-block dropdown-toggle ps-2">{{ Auth::user()->name }}</span>
                </a><!-- End Profile Iamge Icon -->

                <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow profile">
                    <li class="dropdown-header">
                        <h6>{{ Auth::user()->name }}</h6>
                        <span>{{ implode(' | ', Auth::user()->getRoleNames()->toArray()) }}</span>
                    </li>
                    <li>
                        <hr class="dropdown-divider">
                    </li>

                    <li>
                        <a class="dropdown-item d-flex align-items-center" href="{{ route('profile.edit') }}">
                            <i class="bi bi-person"></i>
                            <span>My Profile</span>
                        </a>
                    </li>
                    <li>
                        <hr class="dropdown-divider">
                    </li>

                    <li>
                        <!-- Authentication -->
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf

                            <a class="dropdown-item d-flex align-items-center" href="{{ route('logout') }}"
                               onclick="event.preventDefault();
                                    this.closest('form').submit();"
                            >
                                <i class="bi bi-box-arrow-right"></i>
                                <span>Sign Out</span>
                            </a>
                        </form>
                    </li>

                </ul><!-- End Profile Dropdown Items -->
            </li><!-- End Profile Nav -->

        </ul>
    </nav><!-- End Icons Navigation -->

</header><!-- End Header -->
