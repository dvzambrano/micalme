@extends('templates.NiceAdmin.layout')
@section('topbar')
    @include('templates.NiceAdmin.topbar')
@endsection
@section('sidebar')
    @include('templates.NiceAdmin.sidebar')
@endsection

@section('title', __('registration_ips.title'))

@section('maincontent')
  <div class="page-users admin-clients">
    <header class="users-header">
      <div>
        <h1 class="users-title">{{ __('registration_ips.title') }}</h1>
        <p class="users-subtitle">{{ __('registration_ips.scope') }}</p>
      </div>
      <a class="users-btn-ghost" href="{{ route('dashboard') }}">{{ __('registration_ips.back') }}</a>
    </header>

    @if (session('status'))
      <p class="alert alert-success" role="status">{{ session('status') }}</p>
    @endif
    <section class="card users-card" aria-labelledby="registration-ip-blocks">
      <div class="card-body">
        <h2 class="dash-card-title" id="registration-ip-blocks">{{ __('registration_ips.active') }}</h2>
        <div class="table-responsive">
          <table class="table align-middle users-table mb-0">
            <thead>
              <tr>
                <th scope="col">{{ __('registration_ips.ip') }}</th>
                <th scope="col">{{ __('registration_ips.offenses') }}</th>
                <th scope="col">{{ __('registration_ips.expires') }}</th>
                <th scope="col">{{ __('registration_ips.actions') }}</th>
              </tr>
            </thead>
            <tbody>
              @forelse ($blocks as $block)
                <tr>
                  <td><code>{{ $block->ip }}</code></td>
                  <td>{{ $block->offenses ?: '—' }}</td>
                  <td>{{ $block->permanent ? __('registration_ips.permanent') : $block->expires_at.' UTC' }}</td>
                  <td>
                    <form method="POST" action="{{ route('admin.registration-ips.destroy') }}">
                      @csrf
                      @method('DELETE')
                      <input type="hidden" name="ip" value="{{ $block->ip }}">
                      <button class="users-btn-ghost" type="submit">{{ __('registration_ips.unblock') }}</button>
                    </form>
                  </td>
                </tr>
              @empty
                <tr><td colspan="4">{{ __('registration_ips.no_blocks') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        {{ $blocks->links() }}
      </div>
    </section>
  </div>
@endsection
