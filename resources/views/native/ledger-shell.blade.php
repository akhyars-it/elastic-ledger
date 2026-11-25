{{-- `php` serves this app's own Laravel routes through the on-device PHP runtime (with JS and
     DOM storage enabled, as Inertia needs); `fullscreen` fills the screen edge to edge. --}}
<native:webview php src="/dashboard" fullscreen />
