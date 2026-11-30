<?php
// C:\xampp\htdocs\sh-ornate-admin\login.php
session_name('SH_ORNATE_ADMIN_SESS');
session_start();
require_once __DIR__ . '/config/database.php';

// Redirect if already logged in
if (!empty($_SESSION['admin_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $pass  = $_POST['password'] ?? '';

    if ($email === '' || $pass === '') {
        $error = 'Please enter both administrator email and password.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM admins WHERE email = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$email]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($pass, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_id']   = (int)$admin['id'];
            $_SESSION['admin_name'] = $admin['name'];
            $_SESSION['admin_role'] = $admin['role'];

            logAdminAction($pdo, (int)$admin['id'], 'ADMIN_LOGIN', 'Logged into standalone admin panel');
            header('Location: index.php');
            exit;
        } else {
            $error = 'Invalid administrator email or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome – SH ORNATE Admin Portal</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Anton&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                        display: ['"Anton"', 'sans-serif'],
                    },
                    colors: {
                        peacockBlue: '#0B4F6C',
                        peacockGreen: '#0E6B5C',
                        champagneGold: '#D4AF37',
                        ivoryBg: '#FAF8F2',
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-[#F2F3F5] min-h-screen flex items-center justify-center p-4 sm:p-8 overflow-x-hidden">

    <!-- Outer Wrapper with Decorative Corner Shapes (Matches Reference Mockup) -->
    <div class="relative w-full max-w-[960px]">

        <!-- Top-Left Decorative Champagne Gold Circle -->
        <div class="hidden sm:block absolute -top-6 -left-6 w-16 h-16 rounded-full bg-champagneGold/90 z-0"></div>

        <!-- Bottom-Right Decorative Peacock Green Circle -->
        <div class="hidden sm:block absolute -bottom-7 -right-7 w-20 h-20 rounded-full bg-peacockGreen/85 z-0"></div>

        <!-- Main White Split Card -->
        <div class="relative z-10 bg-white rounded-[28px] shadow-[0_25px_60px_-15px_rgba(11,79,108,0.14)] p-4 sm:p-6 grid grid-cols-1 md:grid-cols-12 gap-6 items-stretch overflow-hidden">

            <!-- Bottom-Left Sunburst Motif inside Card Edge (Matches Reference Mockup) -->
            <svg class="hidden sm:block absolute -bottom-8 -left-8 w-28 h-28 text-champagneGold/75 pointer-events-none" viewBox="0 0 100 100" fill="currentColor">
                <?php for ($i = 0; $i < 16; $i++): ?>
                    <rect x="48" y="4" width="4" height="24" rx="2" transform="rotate(<?= $i * 22.5 ?> 50 50)"/>
                <?php endfor; ?>
            </svg>

            <!-- LEFT COLUMN: Welcome Form (6 Cols) -->
            <div class="md:col-span-6 flex flex-col justify-center px-4 sm:px-10 py-8 relative z-10">

                <!-- Brand Tag -->
                <div class="text-center mb-2">
                    <span class="inline-block text-[10px] font-bold uppercase tracking-[0.28em] text-peacockGreen bg-ivoryBg border border-amber-200/80 px-3 py-1 rounded-full">
                        SH ORNATE • BEYOND ADORNMENT
                    </span>
                </div>

                <!-- Bold Display Headline (Matches "Welcome" in Mockup) -->
                <h1 class="font-display text-4xl sm:text-5xl text-center text-[#18181B] tracking-wide uppercase mt-1">
                    Welcome
                </h1>
                <p class="text-xs text-center text-slate-500 mt-1.5 mb-7">
                    We are glad to see you back in the Admin Console
                </p>

                <?php if ($error): ?>
                    <div class="mb-4 px-4 py-2.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs text-center font-medium">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" class="space-y-3.5">
                    <!-- Email / Username Input -->
                    <div class="relative">
                        <span class="absolute inset-y-0 left-4 flex items-center text-slate-500">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                            </svg>
                        </span>
                        <input type="email" name="email" placeholder="Admin Email (admin1@shornate.com)" required
                               value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                               class="w-full bg-[#F2F2F2] text-xs text-slate-800 placeholder-slate-500 rounded-xl pl-11 pr-4 py-3.5 focus:outline-none focus:ring-2 focus:ring-peacockBlue/30 focus:bg-white border border-transparent focus:border-peacockBlue/30 transition">
                    </div>

                    <!-- Password Input -->
                    <div class="relative">
                        <span class="absolute inset-y-0 left-4 flex items-center text-slate-500">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                            </svg>
                        </span>
                        <input type="password" id="adminPass" name="password" placeholder="Password" required
                               class="w-full bg-[#F2F2F2] text-xs text-slate-800 placeholder-slate-500 rounded-xl pl-11 pr-10 py-3.5 focus:outline-none focus:ring-2 focus:ring-peacockBlue/30 focus:bg-white border border-transparent focus:border-peacockBlue/30 transition">
                        <button type="button" onclick="togglePass()" class="absolute inset-y-0 right-3.5 flex items-center text-slate-400 hover:text-peacockBlue">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                        </button>
                    </div>

                    <!-- Primary Login Button (Matches Solid Dark Pill Button in Mockup) -->
                    <button type="submit"
                            class="w-full bg-[#18181B] hover:bg-peacockBlue text-white text-xs font-bold uppercase tracking-widest py-3.5 rounded-xl shadow-md transition duration-200 mt-1">
                        Next
                    </button>
                </form>

                <!-- Divider + Quick Demo Credential Fillers (Matches "Login with Others" Section in Mockup) -->
                <div class="relative my-6 flex items-center justify-center">
                    <div class="border-t border-slate-200 w-full"></div>
                    <span class="bg-white px-3 text-[11px] text-slate-500 whitespace-nowrap">
                        <strong class="text-slate-800">Quick Access</strong> Admin Accounts
                    </span>
                    <div class="border-t border-slate-200 w-full"></div>
                </div>

                <div class="space-y-2.5">
                    <button type="button" onclick="fillDemo('admin1@shornate.com')"
                            class="w-full flex items-center justify-center gap-2.5 border border-slate-200 hover:border-peacockBlue/50 hover:bg-ivoryBg/60 rounded-xl py-2.5 px-4 text-xs text-slate-700 transition">
                        <span class="w-5 h-5 rounded-full bg-peacockBlue text-champagneGold font-bold text-[10px] flex items-center justify-center">1</span>
                        <span>Sign in as <strong>Primary Admin 1</strong></span>
                    </button>

                    <button type="button" onclick="fillDemo('admin2@shornate.com')"
                            class="w-full flex items-center justify-center gap-2.5 border border-slate-200 hover:border-peacockGreen/50 hover:bg-ivoryBg/60 rounded-xl py-2.5 px-4 text-xs text-slate-700 transition">
                        <span class="w-5 h-5 rounded-full bg-peacockGreen text-champagneGold font-bold text-[10px] flex items-center justify-center">2</span>
                        <span>Sign in as <strong>Operations Admin 2</strong></span>
                    </button>
                </div>
            </div>

            <!-- RIGHT COLUMN: Rounded Luxury Jewellery Artwork Card (6 Cols) -->
            <div class="md:col-span-6 relative rounded-[22px] overflow-hidden min-h-[380px] sm:min-h-[470px] bg-gradient-to-br from-peacockBlue via-[#0D5C75] to-peacockGreen flex flex-col justify-between p-7 text-white">

                <!-- High-Resolution Indian Bridal Jewellery Visual (Works Offline via SVG Fallback + Online Photo) -->
                <img src="https://images.unsplash.com/photo-1611591437281-460bfbe1220a?auto=format&fit=crop&w=900&q=80"
                     alt="SH ORNATE Luxury Bridal Jewellery"
                     onerror="this.style.display='none'"
                     class="absolute inset-0 w-full h-full object-cover mix-blend-luminosity opacity-45">

                <!-- Brand Colour Gradient Overlay -->
                <div class="absolute inset-0 bg-gradient-to-t from-peacockBlue/95 via-peacockBlue/35 to-peacockGreen/40"></div>

                <!-- Decorative Gold Arch Frame (Echoes the Archway in Your Mockup) -->
                <div class="relative z-10 flex justify-between items-center">
                    <span class="px-3 py-1 rounded-full bg-white/15 backdrop-blur-xs text-[10px] font-semibold tracking-widest uppercase text-champagneGold border border-champagneGold/40">
                        Sales & Rental ERP
                    </span>
                    <span class="text-xs font-serif tracking-widest text-champagneGold">SH ORNATE</span>
                </div>

                <!-- Center Ornate Mandala / Jewellery Emblem -->
                <div class="relative z-10 my-auto flex flex-col items-center text-center py-6">
                    <div class="w-28 h-28 rounded-full border-2 border-champagneGold/60 bg-white/10 backdrop-blur-xs flex items-center justify-center shadow-2xl">
                        <svg class="w-14 h-14 text-champagneGold" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.3" d="M12 3l3.09 6.26L22 10.27l-5 4.87 1.18 6.88L12 18.77l-6.18 3.25L7 15.14 2 10.27l6.91-1.01L12 3z"/>
                        </svg>
                    </div>
                    <p class="mt-5 font-serif text-lg sm:text-xl font-semibold text-ivoryBg leading-snug max-w-xs">
                        “Where Every Occasion Becomes an Expression of Elegance.”
                    </p>
                </div>

                <!-- Bottom System Status Strip -->
                <div class="relative z-10 bg-white/10 backdrop-blur-md border border-white/15 rounded-2xl p-3.5 flex items-center justify-between text-[11px]">
                    <div>
                        <p class="font-semibold text-champagneGold">Centralised Inventory & Calendar</p>
                        <p class="text-teal-100 text-[10px]">Sales • Rentals • Deposits • WhatsApp Desk</p>
                    </div>
                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-400 ring-4 ring-emerald-400/20"></span>
                </div>
            </div>

        </div>
    </div>

    <script>
        function togglePass() {
            const input = document.getElementById('adminPass');
            input.type = (input.type === 'password') ? 'text' : 'password';
        }

        function fillDemo(email) {
            document.querySelector('input[name="email"]').value = email;
            document.getElementById('adminPass').value = 'password';
        }
    </script>
</body>
</html>