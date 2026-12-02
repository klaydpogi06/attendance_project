<?php // Shared page footer; closes the role-aware layout opened in header.php. ?>
        </main>
    <?php if (!empty($user)): ?>
    </div>
    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
    </div><!-- /.app-shell -->
    <?php else: ?>
</div>
    <?php endif; ?>

<!-- One shared, branded confirmation / alert dialog for all CampusPulse pages. -->
<div class="modal fade campus-dialog-modal" id="campusPulseDialog" tabindex="-1" aria-labelledby="campusPulseDialogTitle" aria-describedby="campusPulseDialogMessage" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body text-center">
                <div class="campus-dialog-icon" id="campusPulseDialogIcon" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <div class="campus-dialog-kicker">CAMPUSPULSE</div>
                <h2 class="campus-dialog-title" id="campusPulseDialogTitle">Confirm this action</h2>
                <p class="campus-dialog-message" id="campusPulseDialogMessage"></p>
                <div class="campus-dialog-actions">
                    <button type="button" class="btn campus-dialog-cancel" data-campus-dialog-cancel>Cancel</button>
                    <button type="button" class="btn campus-dialog-confirm" data-campus-dialog-confirm>Continue</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(() => {
    const modalElement = document.getElementById('campusPulseDialog');
    if (!modalElement || !window.bootstrap?.Modal) return;

    const titleElement = document.getElementById('campusPulseDialogTitle');
    const messageElement = document.getElementById('campusPulseDialogMessage');
    const iconElement = document.getElementById('campusPulseDialogIcon');
    const iconGlyph = iconElement?.querySelector('i');
    const cancelButton = modalElement.querySelector('[data-campus-dialog-cancel]');
    const confirmButton = modalElement.querySelector('[data-campus-dialog-confirm]');
    const modal = window.bootstrap.Modal.getOrCreateInstance(modalElement, {backdrop: true, keyboard: true, focus: true});
    const queue = [];
    let activeDialog = null;

    const toneConfig = {
        danger: {icon: 'bi-trash3-fill', confirmClass: 'campus-dialog-confirm-danger'},
        warning: {icon: 'bi-exclamation-triangle-fill', confirmClass: 'campus-dialog-confirm-warning'},
        primary: {icon: 'bi-check-circle-fill', confirmClass: 'campus-dialog-confirm-primary'},
        info: {icon: 'bi-info-circle-fill', confirmClass: 'campus-dialog-confirm-primary'}
    };

    function settleActive(value) {
        if (!activeDialog || activeDialog.settled) return;
        activeDialog.settled = true;
        activeDialog.resolve(value);
    }

    function showNextDialog() {
        if (activeDialog || queue.length === 0) return;
        activeDialog = queue.shift();
        const config = activeDialog.config;
        const tone = toneConfig[config.tone] ? config.tone : 'danger';
        const toneDetails = toneConfig[tone];

        modalElement.dataset.dialogTone = tone;
        titleElement.textContent = config.title;
        messageElement.textContent = config.message;
        if (iconGlyph) iconGlyph.className = `bi ${config.icon || toneDetails.icon}`;
        confirmButton.textContent = config.confirmText;
        cancelButton.textContent = config.cancelText;
        cancelButton.hidden = config.mode === 'alert';
        modalElement.classList.toggle('campus-dialog-alert-mode', config.mode === 'alert');
        confirmButton.className = `btn campus-dialog-confirm ${toneDetails.confirmClass}`;
        modal.show();
    }

    function enqueueDialog(config) {
        return new Promise((resolve) => {
            queue.push({config, resolve, settled: false});
            showNextDialog();
        });
    }

    cancelButton?.addEventListener('click', () => {
        settleActive(false);
        modal.hide();
    });
    confirmButton?.addEventListener('click', () => {
        settleActive(true);
        modal.hide();
    });
    modalElement.addEventListener('hidden.bs.modal', () => {
        // Escape and backdrop dismissal always count as Cancel.
        settleActive(false);
        activeDialog = null;
        window.setTimeout(showNextDialog, 40);
    });

    window.CampusPulseDialog = {
        confirm(message, options = {}) {
            return enqueueDialog({
                mode: 'confirm',
                title: String(options.title || 'Are you sure?'),
                message: String(message ?? ''),
                confirmText: String(options.confirmText || 'Continue'),
                cancelText: String(options.cancelText || 'Cancel'),
                tone: options.tone || 'danger',
                icon: options.icon || ''
            });
        },
        alert(message, options = {}) {
            return enqueueDialog({
                mode: 'alert',
                title: String(options.title || 'Something needs your attention'),
                message: String(message ?? ''),
                confirmText: String(options.buttonText || 'Got it'),
                cancelText: '',
                tone: options.tone || 'warning',
                icon: options.icon || ''
            });
        }
    };

    // Route every ordinary JavaScript alert through the CampusPulse design.
    // Confirmation prompts are migrated to the asynchronous dialog API below.
    const nativeAlert = window.alert.bind(window);
    window.alert = (message) => {
        if (window.CampusPulseDialog) {
            window.CampusPulseDialog.alert(String(message ?? ''));
            return;
        }
        nativeAlert(String(message ?? ''));
    };

    // Any form carrying data-confirm-message receives the shared modal before
    // submission. The one-time bypass prevents a second confirmation on submit.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
        const confirmationElement = submitter?.hasAttribute('data-confirm-message') ? submitter : form;
        if (!confirmationElement.hasAttribute('data-confirm-message')) return;

        if (form.dataset.campusDialogConfirmed === '1') {
            delete form.dataset.campusDialogConfirmed;
            return;
        }
        if (form.dataset.campusDialogPending === '1') {
            event.preventDefault();
            return;
        }

        event.preventDefault();
        form.dataset.campusDialogPending = '1';
        window.CampusPulseDialog.confirm(confirmationElement.dataset.confirmMessage || 'Continue with this action?', {
            title: confirmationElement.dataset.confirmTitle || 'Please confirm',
            confirmText: confirmationElement.dataset.confirmConfirmText || 'Continue',
            cancelText: confirmationElement.dataset.confirmCancelText || 'Cancel',
            tone: confirmationElement.dataset.confirmTone || 'danger',
            icon: confirmationElement.dataset.confirmIcon || ''
        }).then((confirmed) => {
            delete form.dataset.campusDialogPending;
            if (!confirmed) return;
            form.dataset.campusDialogConfirmed = '1';
            if (typeof form.requestSubmit === 'function') {
                if (submitter && submitter.form === form) form.requestSubmit(submitter);
                else form.requestSubmit();
            } else {
                HTMLFormElement.prototype.submit.call(form);
            }
        }).catch(() => {
            delete form.dataset.campusDialogPending;
        });
    });
})();
</script>

<script>
(() => {
    const body = document.body;
    const toggle = document.getElementById('sidebarToggle');
    const backdrop = document.getElementById('sidebarBackdrop');
    const search = document.getElementById('sidebarSearch');

    // The Student Dashboard and Available attendance links intentionally share
    // a PHP page. Use the #available-attendance fragment to distinguish their
    // selected states, and let the native anchor scroll to the attendance card.
    const studentDashboardNav = document.querySelector('[data-student-nav="dashboard"]');
    const studentAvailableNav = document.querySelector('[data-student-nav="available-attendance"]');
    const syncStudentDashboardNav = () => {
        if (!studentDashboardNav || !studentAvailableNav) return;
        const dashboardPath = new URL(studentDashboardNav.href, window.location.href).pathname;
        if (window.location.pathname !== dashboardPath) return;
        const isAvailableSelected = window.location.hash === '#available-attendance';
        studentDashboardNav.classList.toggle('active', !isAvailableSelected);
        studentAvailableNav.classList.toggle('active', isAvailableSelected);
        if (isAvailableSelected) {
            studentAvailableNav.setAttribute('aria-current', 'page');
            studentDashboardNav.removeAttribute('aria-current');
        } else {
            studentDashboardNav.setAttribute('aria-current', 'page');
            studentAvailableNav.removeAttribute('aria-current');
        }
    };
    syncStudentDashboardNav();
    window.addEventListener('hashchange', syncStudentDashboardNav);

    const closeSidebar = () => {
        body.classList.remove('sidebar-open');
        toggle?.setAttribute('aria-expanded', 'false');
    };

    toggle?.addEventListener('click', () => {
        const isOpen = body.classList.toggle('sidebar-open');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
    backdrop?.addEventListener('click', closeSidebar);
    document.querySelectorAll('[data-nav-item]').forEach((link) => {
        link.addEventListener('click', closeSidebar);
    });
    window.addEventListener('resize', () => {
        if (window.innerWidth > 991) closeSidebar();
    });

    search?.addEventListener('input', () => {
        const query = search.value.trim().toLocaleLowerCase();
        document.querySelectorAll('[data-nav-item]').forEach((link) => {
            link.hidden = query !== '' && !link.textContent.toLocaleLowerCase().includes(query);
        });
        document.querySelectorAll('.sidebar-section-title').forEach((heading) => {
            const nav = heading.nextElementSibling;
            if (!nav?.classList.contains('sidebar-nav')) return;
            const visible = [...nav.querySelectorAll('[data-nav-item]')].some((link) => !link.hidden);
            heading.hidden = query !== '' && !visible;
            nav.hidden = query !== '' && !visible;
        });
    });

    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && search) {
            event.preventDefault();
            search.focus();
        }
        if (event.key === 'Escape') closeSidebar();
    });
})();
</script>
</body>
</html>
