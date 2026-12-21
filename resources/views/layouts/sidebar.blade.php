<aside class="main-sidebar sidebar-dark-primary elevation-4">
    {{-- <a href="index3.html" class="brand-link">
        <img src="{{ asset('assets/img/AdminLTELogo.png') }}" alt="AdminLTE Logo"
            class="brand-image img-circle elevation-3" style="opacity: .8">
        <span class="brand-text font-weight-light">{{ env('APP_NAME') }}</span>
    </a> --}}

    <div class="sidebar">
        <div class="user-panel mt-3 pb-3 mb-3 d-flex">
            <div class="image">
                <img src="{{ asset('assets/img/user1-128x128.jpg') }}" class="img-circle elevation-2" alt="User Image">
            </div>
            <div class="info">
                <a href="#" class="d-block">{{ Auth::user()->name }}</a>
            </div>
        </div>

        <nav class="mt-2">
            <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu"
                data-accordion="false">
                <li class="nav-item">
                    <a 
                    href="{{ route('home') }}"
                        class="{{ Request::is('home') ? 'nav-link active' : 'nav-link' }}"
                        >
                        <i class="nav-icon fas fa-chart-pie"></i>
                        <p>
                            Dashboard
                        </p>
                    </a>
                </li>
                   <li class="nav-item">
                    <a 
                    href="{{ route('league.index') }}"
                        class="{{ Request::is('league') || Request::is('league/*') ? 'nav-link active' : 'nav-link' }}"
                        
                        >
                        <i class="nav-icon fas fa-map"></i>
                        <p>
                          League
                        </p>
                    </a>
                </li>
                <li class="nav-item">
                    <a 
                    href="{{ route('players.index') }}"
                        class="{{ Request::is('players') || Request::is('players/*') ? 'nav-link active' : 'nav-link' }}"
                      
                        >
                        <i class="nav-icon fas fa-users"></i>
                        <p>
                            Players
                        </p>
                    </a>
                </li>
                <li class="nav-item">
                    <a
                    href="{{ route('play.index') }}"
                        class="{{ Request::is('play') ? 'nav-link active' : 'nav-link' }}"
                        >
                        <i class="nav-icon fas fa-video"></i>
                        <p>
                            Plays
                        </p>
                    </a>
                </li>
                <li class="nav-item">
                    <a
                    href="{{ route('play.global') }}"
                        class="{{ Request::is('play/global') ? 'nav-link active' : 'nav-link' }}"
                        style="padding-left: 2.5rem;"
                        >
                        <i class="far fa-circle nav-icon"></i>
                        <p>
                            Global Plays
                        </p>
                    </a>
                </li>

                <li class="nav-item">
                    <a
                    href="{{ route('games.restore') }}"
                        class="{{ Request::is('restore-games') ? 'nav-link active' : 'nav-link' }}"
                        >
                        <i class="nav-icon fas fa-undo"></i>
                        <p>
                            Restore Games
                        </p>
                    </a>
                </li>

                    <li class="nav-item">
                    <a
                    href="{{ route('users.index') }}"
                        class="{{ Request::is('play') || Request::is('users/*') ? 'nav-link active' : 'nav-link' }}"
                        >
                        <i class="nav-icon fas fa-video"></i>
                        <p>
                            Users
                        </p>
                    </a>
                </li>

                <li class="nav-item">
                    <a
                    href="{{ route('roles.index') }}"
                        class="{{ Request::is('roles') || Request::is('roles/*') ? 'nav-link active' : 'nav-link' }}"
                        >
                        <i class="nav-icon fas fa-user-shield"></i>
                        <p>
                            Roles
                        </p>
                    </a>
                </li>

                {{-- Same test the route applies (EnsureAdminPanelAccess), so the
                     item is visible to exactly the people who can open it.
                     Was @hasrole('super_admin'), which hid it from the live
                     administrator wherever that role has not been seeded. --}}
                @if (auth()->user()?->canAccessAdminPanel())
                    <li class="nav-item">
                        <a
                        href="{{ route('admin.subscriptions.index') }}"
                            class="{{ Request::is('admin/subscriptions*') ? 'nav-link active' : 'nav-link' }}"
                            >
                            <i class="nav-icon fas fa-id-card"></i>
                            <p>
                                Subscription Management
                            </p>
                        </a>
                    </li>
                @endif

                {{-- Shown to anyone this panel already lets in, which is the same
                     test the route itself applies (EnsureAdminPanelAccess).
                     Deliberately not @hasrole('super_admin'): that role does not
                     exist on every environment, and the item would then be
                     invisible to the real administrator. --}}
                @if (auth()->user()?->canAccessAdminPanel())
                    <li class="nav-item">
                        <a
                        href="{{ route('admin.features.settings.edit') }}"
                            class="{{ Request::is('admin/features*') ? 'nav-link active' : 'nav-link' }}"
                            >
                            <i class="nav-icon fas fa-toggle-on"></i>
                            <p>
                                Feature Settings
                            </p>
                        </a>
                    </li>
                @endif

                {{-- <li class="nav-item">
                    <a
                    href="{{ route('permissions.index') }}"
                        class="{{ Request::is('permissions') || Request::is('permissions/*') ? 'nav-link active' : 'nav-link' }}"
                        >
                        <i class="nav-icon fas fa-key"></i>
                        <p>
                            Permissions
                        </p>
                    </a>
                </li> --}}


                {{-- <li class="nav-item">
                    <a
                    href="{{ route('withdraw.index') }}"
                        class="{{ Request::is('admin/withdraw/*') || Request::is('admin/withdraw') ? 'nav-link active' : 'nav-link' }}"
                         
                        >
                        <i class="nav-icon fas fa-list-ol"></i>
                        <p>
                           Team
                        </p>
                    </a>
                </li> --}}
               

            </ul>
        </nav>
    </div>
</aside>
