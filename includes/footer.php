<?php
// C:\xampp\htdocs\sh-ornate-admin\includes\footer.php
?>
        </main>

        <!-- Clean Admin Workspace Footer -->
        <footer class="px-4 sm:px-6 lg:px-8 py-4 border-t border-slate-100 bg-white flex flex-col lg:flex-row justify-between items-center gap-2.5 lg:gap-4 text-[11px] text-slate-400 text-center lg:text-left">
            <div class="flex flex-wrap items-center justify-center lg:justify-start gap-1.5 sm:gap-2">
                <span class="w-2 h-2 rounded-full bg-peacockGreen shrink-0"></span>
                <span>
                    <strong class="text-peacockBlue font-semibold">SH ORNATE – BEYOND ADORNMENT</strong>
                    <span class="hidden sm:inline"> • Centralized Sales &amp; Rental Console</span>
                </span>
            </div>

            <div class="flex flex-wrap items-center justify-center lg:justify-end gap-x-3 sm:gap-x-4 gap-y-1.5">
                <a href="<?= WEBSITE_URL ?>/index.php" target="_blank" rel="noopener noreferrer"
                    class="text-peacockBlue hover:text-peacockGreen font-medium transition whitespace-nowrap">
                    Open Live Website ↗
                </a>
                <span class="text-slate-300">•</span>
                <a href="security.php" class="hover:text-slate-600 transition whitespace-nowrap">
                    Audit Logs &amp; Backup
                </a>
                <span class="hidden md:inline text-slate-300">|</span>
                <span class="w-full md:w-auto text-[10px] sm:text-[11px]">
                    Developed by <strong class="text-slate-500 font-medium">1 Milestone Technology Solution Pvt. Ltd.</strong>
                </span>
            </div>
        </footer>

    </div> <!-- End Right Workspace -->
</div> <!-- End Min-H-Screen Flex Wrapper -->

<script>
    // Close notification dropdown when clicking outside
    document.addEventListener('click', function (e) {
        const dropdown = document.getElementById('notifDropdown');
        if (dropdown && !dropdown.classList.contains('hidden')) {
            if (!e.target.closest('#notifDropdown') && !e.target.closest('button[onclick*="notifDropdown"]')) {
                dropdown.classList.add('hidden');
            }
        }
    });
</script>
</body>
</html>