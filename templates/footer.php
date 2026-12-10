<?php if (!isset($useAppShell)) { $useAppShell = false; } ?>
<?php if ($useAppShell): ?>
            </div>
        </main>
        <footer class="footer">
            <div class="container">
                <small>สงวนลิขสิทธิ์ &copy; <?= date('Y') ?> <?= h(APP_NAME) ?></small>
            </div>
        </footer>
    </div>
</div>
    <button class="app-back-to-top" id="backToTop" type="button" aria-label="กลับขึ้นด้านบน" title="กลับขึ้นด้านบน">↑</button>
<script>
(() => {
    const appShell = document.getElementById('appShell');
    const sideToggle = document.getElementById('sideToggle');
    const sideNav = document.getElementById('sideNav');
    const sideOverlay = document.getElementById('sideOverlay');
    const notifToggle = document.getElementById('notifToggle');
    const notifWrap = document.getElementById('notifWrap');
    const notifMenu = document.getElementById('notifMenu');
    const userMenuToggle = document.getElementById('userMenuToggle');
    const userMenuWrap = document.getElementById('userMenuWrap');
    const userMenuDropdown = document.getElementById('userMenuDropdown');
    const profileModal = document.getElementById('profileModal');
    const openProfileButtons = document.querySelectorAll('[data-open-profile-modal]');
    const closeProfileButtons = profileModal ? profileModal.querySelectorAll('[data-close-profile-modal]') : [];
    const themeToggle = document.getElementById('themeToggle');
    const themeToggleIcon = document.getElementById('themeToggleIcon');
    const themeToggleLabel = document.getElementById('themeToggleLabel');
    const backToTop = document.getElementById('backToTop');

    const updateThemeToggle = () => {
        const isDark = document.documentElement.dataset.theme === 'dark';
        themeToggleIcon.textContent = isDark ? '☀' : '☾';
        themeToggleLabel.textContent = isDark ? 'ธีมสว่าง' : 'ธีมมืด';
        themeToggle.setAttribute('aria-label', isDark ? 'เปลี่ยนเป็นธีมสว่าง' : 'เปลี่ยนเป็นธีมมืด');
    };

    updateThemeToggle();
    themeToggle.addEventListener('click', () => {
        const isDark = document.documentElement.dataset.theme !== 'dark';
        if (isDark) {
            document.documentElement.dataset.theme = 'dark';
            localStorage.setItem('index2-theme', 'dark');
        } else {
            delete document.documentElement.dataset.theme;
            localStorage.setItem('index2-theme', 'light');
        }
        updateThemeToggle();
    });

    const updateBackToTop = () => {
        backToTop.classList.toggle('visible', window.scrollY > 320);
    };
    window.addEventListener('scroll', updateBackToTop, { passive: true });
    backToTop.addEventListener('click', () => {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    updateBackToTop();

    const isMobileNav = () => window.matchMedia('(max-width: 1024px)').matches;
    let mobileNav = isMobileNav();

    const syncBodyNavState = () => {
        if (!appShell) {
            document.body.classList.remove('nav-open');
            return;
        }
        const navIsOpen = appShell.classList.contains('nav-open');
        document.body.classList.toggle('nav-open', navIsOpen);
    };

    const closeSideNav = () => {
        if (!appShell || !sideToggle) {
            return;
        }
        if (isMobileNav()) {
            appShell.classList.remove('nav-open');
        } else {
            appShell.classList.add('nav-collapsed');
        }
        sideToggle.setAttribute('aria-expanded', 'false');
        syncBodyNavState();
    };

    const openSideNav = () => {
        if (!appShell || !sideToggle) {
            return;
        }
        if (isMobileNav()) {
            appShell.classList.add('nav-open');
        } else {
            appShell.classList.remove('nav-collapsed');
        }
        sideToggle.setAttribute('aria-expanded', 'true');
        syncBodyNavState();
    };

    if (sideToggle && appShell) {
        sideToggle.setAttribute('aria-expanded', isMobileNav()
            ? (appShell.classList.contains('nav-open') ? 'true' : 'false')
            : (appShell.classList.contains('nav-collapsed') ? 'false' : 'true'));
        sideToggle.addEventListener('click', () => {
            const navIsOpen = isMobileNav()
                ? appShell.classList.contains('nav-open')
                : !appShell.classList.contains('nav-collapsed');
            if (navIsOpen) {
                closeSideNav();
            } else {
                openSideNav();
            }
        });

        window.addEventListener('resize', () => {
            const nextMobileNav = isMobileNav();
            if (nextMobileNav === mobileNav) {
                return;
            }
            mobileNav = nextMobileNav;
            appShell.classList.remove('nav-open', 'nav-collapsed');
            sideToggle.setAttribute('aria-expanded', mobileNav ? 'false' : 'true');
            syncBodyNavState();
        });
    }

    if (sideOverlay) {
        sideOverlay.addEventListener('click', closeSideNav);
    }

    if (sideNav) {
        sideNav.addEventListener('click', (event) => {
            if (!(event.target instanceof Element)) {
                return;
            }
            const link = event.target.closest('a');
            if (!link) {
                return;
            }
            if (isMobileNav()) {
                closeSideNav();
            }
        });
    }

    const closeNotif = () => {
        if (!notifMenu || !notifToggle) {
            return;
        }
        notifMenu.classList.remove('open');
        notifToggle.setAttribute('aria-expanded', 'false');
    };

    const toggleNotif = () => {
        if (!notifMenu || !notifToggle) {
            return;
        }
        const willOpen = !notifMenu.classList.contains('open');
        notifMenu.classList.toggle('open', willOpen);
        notifToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    };

    if (notifToggle) {
        notifToggle.addEventListener('click', (event) => {
            event.stopPropagation();
            if (userMenuDropdown && userMenuDropdown.classList.contains('open')) {
                userMenuDropdown.classList.remove('open');
                if (userMenuToggle) {
                    userMenuToggle.setAttribute('aria-expanded', 'false');
                }
            }
            toggleNotif();
        });
    }

    const closeUserMenu = () => {
        if (!userMenuDropdown || !userMenuToggle) {
            return;
        }
        userMenuDropdown.classList.remove('open');
        userMenuToggle.setAttribute('aria-expanded', 'false');
    };

    const toggleUserMenu = () => {
        if (!userMenuDropdown || !userMenuToggle) {
            return;
        }
        const willOpen = !userMenuDropdown.classList.contains('open');
        userMenuDropdown.classList.toggle('open', willOpen);
        userMenuToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    };

    if (userMenuToggle) {
        userMenuToggle.addEventListener('click', (event) => {
            event.stopPropagation();
            closeNotif();
            toggleUserMenu();
        });
    }

    const openProfileModal = () => {
        if (!profileModal) {
            return;
        }
        closeUserMenu();
        closeNotif();
        profileModal.classList.add('open');
        profileModal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
    };

    const closeProfileModal = () => {
        if (!profileModal) {
            return;
        }
        profileModal.classList.remove('open');
        profileModal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
    };

    openProfileButtons.forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            openProfileModal();
        });
    });

    closeProfileButtons.forEach((button) => {
        button.addEventListener('click', closeProfileModal);
    });

    if (profileModal) {
        profileModal.addEventListener('click', (event) => {
            if (event.target === profileModal) {
                closeProfileModal();
            }
        });
        if (profileModal.dataset.autoOpen === '1') {
            document.body.classList.add('modal-open');
        }
    }

    document.addEventListener('click', (event) => {
        if (notifWrap && notifMenu && !notifWrap.contains(event.target)) {
            closeNotif();
        }
        if (userMenuWrap && userMenuDropdown && !userMenuWrap.contains(event.target)) {
            closeUserMenu();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeNotif();
            closeUserMenu();
            closeProfileModal();
            closeSideNav();
        }
    });

    window.addEventListener('resize', () => {
        if (window.matchMedia('(min-width: 1025px)').matches) {
            closeSideNav();
        }
    });

    syncBodyNavState();
})();
</script>
<?php else: ?>
</main>
<footer class="footer">
    <div class="container">
        <small>สงวนลิขสิทธิ์ &copy; <?= date('Y') ?> <?= h(APP_NAME) ?></small>
    </div>
</footer>
<?php endif; ?>
<dialog id="productImageDialog" class="product-image-dialog" aria-label="ภาพสินค้า">
    <button class="product-image-dialog-close" type="button" aria-label="ปิดภาพ">ปิด</button>
    <img src="" alt="">
</dialog>
<script>
(() => {
    const dialog = document.getElementById('productImageDialog');
    const dialogImage = dialog ? dialog.querySelector('img') : null;
    if (!(dialog instanceof HTMLElement) || !(dialogImage instanceof HTMLImageElement)) {
        return;
    }

    let scrollLeft = 0;
    let scrollTop = 0;

    const restoreScrollPosition = () => {
        window.scrollTo(scrollLeft, scrollTop);
    };

    const closeDialog = () => {
        if (typeof dialog.close === 'function' && dialog.hasAttribute('open')) {
            dialog.close();
            return;
        }

        dialog.removeAttribute('open');
        dialog.removeAttribute('data-fallback-open');
        document.body.classList.remove('product-image-dialog-fallback-open');
        requestAnimationFrame(restoreScrollPosition);
    };

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        const link = event.target.closest('a.product-image-link');
        if (!link) {
            return;
        }

        event.preventDefault();
        const image = link ? link.querySelector('img.product-thumb') : null;
        if (!link || !(image instanceof HTMLImageElement)) {
            return;
        }

        scrollLeft = window.scrollX;
        scrollTop = window.scrollY;
        dialogImage.src = link.href;
        dialogImage.alt = image.alt;

        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) {
                dialog.showModal();
            }
            dialog.focus({ preventScroll: true });
            requestAnimationFrame(restoreScrollPosition);
            return;
        }

        dialog.setAttribute('open', '');
        dialog.setAttribute('data-fallback-open', 'true');
        document.body.classList.add('product-image-dialog-fallback-open');
        dialog.focus({ preventScroll: true });
    });

    dialog.querySelector('.product-image-dialog-close')?.addEventListener('click', closeDialog);
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            closeDialog();
        }
    });
    dialog.addEventListener('close', () => requestAnimationFrame(restoreScrollPosition));
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeDialog();
    });
})();
</script>
</body>
</html>
