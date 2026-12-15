{{-- MAJESTIC BARBER — primer cliente del vertical Barberías (slug "majestic-barber", build_mode = custom_code). --}}
@include('templates.barberia.index', ['brand' => [
    'name'   => ['Majestic', 'Barber'],
    'club'   => 'Club Majestic',
    'logo'   => asset('clientes/majestic-barber/logo.png'),
    'accent' => '#2b6fa8',
    'theme'  => 'majestic',
]])
