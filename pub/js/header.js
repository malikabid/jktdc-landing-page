async function loadComponent(url, placeholderId) {
    const response = await fetch(url);
    const text = await response.text();
    document.getElementById(placeholderId).innerHTML = text;
}

function handleFlexibleMenu() {
    const navbar = document.querySelector('.navbar');
    const navbarList = document.querySelector('.navbar-list');
    
    if (!navbar || !navbarList) return;

    function calculateVisibleItems() {
        // Only run flexible menu on desktop (screens above 768px)
        if (window.innerWidth <= 768) {
            // Remove hidden-item class on mobile to show all items
            const items = Array.from(navbarList.querySelectorAll(':scope > li.hidden-item'));
            items.forEach(item => item.classList.remove('hidden-item'));
            
            // Remove more-menu on mobile
            const moreMenu = navbarList.querySelector('li.more-menu');
            if (moreMenu) {
                moreMenu.remove();
            }
            return;
        }

        const navbarWidth = navbar.offsetWidth;
        // Select ONLY direct children of navbar-list (top-level items only)
        const items = Array.from(navbarList.querySelectorAll(':scope > li:not(.more-menu)'));
        let moreMenu = navbarList.querySelector('li.more-menu');
        
        // Remove hidden-item class temporarily to calculate
        items.forEach(item => item.classList.remove('hidden-item'));
        
        let totalWidth = 0;
        const moreMenuWidth = 80; // Approximate width of ">>" button
        let visibleCount = 0;

        for (let item of items) {
            const itemWidth = item.offsetWidth;
            totalWidth += itemWidth;
            
            if (totalWidth + moreMenuWidth < navbarWidth) {
                visibleCount++;
            } else {
                break;
            }
        }

        // Hide items that don't fit
        items.forEach((item, index) => {
            if (index >= visibleCount) {
                item.classList.add('hidden-item');
            }
        });

        // Show/hide more menu button
        const hiddenItems = items.filter((_, idx) => idx >= visibleCount);
        if (hiddenItems.length > 0) {
            if (!moreMenu) {
                moreMenu = document.createElement('li');
                moreMenu.className = 'more-menu';
                moreMenu.innerHTML = `
                    <a href="#">»</a>
                    <ul class="more-menu-dropdown"></ul>
                `;
                navbarList.appendChild(moreMenu);
            }
            
            const dropdown = moreMenu.querySelector('.more-menu-dropdown');
            dropdown.innerHTML = hiddenItems.map(item => {
                const link = item.querySelector(':scope > a');
                return `<li><a href="${link.href}">${link.textContent}</a></li>`;
            }).join('');
            
            // Adjust position for the more menu
            dropdown.classList.remove('align-left', 'align-right');
            dropdown.style.visibility = 'hidden';
            dropdown.style.display = 'block';
            const rect = dropdown.getBoundingClientRect();
            dropdown.style.visibility = '';
            dropdown.style.display = '';
            
            if (rect.right > window.innerWidth) {
                dropdown.classList.add('align-left');
            } else {
                dropdown.classList.add('align-right');
            }
        } else if (moreMenu) {
            moreMenu.remove();
        }
    }

    // Calculate on resize
    let resizeTimeout;
    window.addEventListener('resize', () => {
        clearTimeout(resizeTimeout);
        resizeTimeout = setTimeout(calculateVisibleItems, 250);
    });

    // Calculate initial state after DOM is fully rendered
    requestAnimationFrame(() => {
        calculateVisibleItems();
    });
}

async function fetchBookingConfig() {
    try {
        const res = await fetch('/admin/api/public/booking-config');
        if (!res.ok) return null;
        return await res.json();
    } catch (err) {
        return null;
    }
}

// Booking QR cards (marked .booking-module-qr, hidden by default) show only while the module is enabled.
function maybeShowBookingModuleQr(cfg) {
    if (!cfg || cfg.module_enabled !== true) return;
    document.querySelectorAll('.booking-module-qr').forEach((el) => {
        el.hidden = false;
    });
}

function maybeInjectBookingNav(cfg) {
    if (!cfg || cfg.module_enabled !== true) return;

    const navbarList = document.querySelector('.navbar-list');
    if (!navbarList) return;

    const themeParam = new URLSearchParams(window.location.search).get('theme');
    const suffix = themeParam
        ? `?theme=${encodeURIComponent(themeParam)}`
        : '';

    const li = document.createElement('li');
    li.innerHTML = `
        <a href="/properties.html${suffix}">Bookings</a>
        <ul>
            <li><a href="/properties.html${suffix}">Browse Properties</a></li>
            <li><a href="/booking-status.html${suffix}">Check My Booking</a></li>
        </ul>
    `;
    // Place Bookings just before Tenders in the main menu; append if Tenders is missing.
    const tendersItem = Array.from(navbarList.querySelectorAll(':scope > li'))
        .find((item) => item.querySelector(':scope > a[href^="/tenders.html"]'));
    if (tendersItem) {
        navbarList.insertBefore(li, tendersItem);
    } else {
        navbarList.appendChild(li);
    }
}

// Dev Mode notice: shown only on the booking pages while the setting is on.
const DEV_MODE_BANNER_PAGE_PATTERN = /\/(properties|property|booking-status)\.html$/;
const DEV_MODE_BANNER_DEFAULT_TEXT = 'DEV MODE IS ON. Bookings and payments made on this site are NOT VALID.';

function isDevModeBannerPage(pathname) {
    return DEV_MODE_BANNER_PAGE_PATTERN.test(pathname || '');
}

function maybeShowDevModeBanner(cfg, pathname = window.location.pathname) {
    if (!cfg || cfg.dev_mode !== true) return;
    if (!isDevModeBannerPage(pathname)) return;

    const banner = document.createElement('div');
    banner.className = 'dev-mode-banner';
    banner.setAttribute('role', 'alert');
    // textContent keeps the admin-set text as plain text.
    banner.textContent = (cfg.dev_mode_banner_text || '').trim() || DEV_MODE_BANNER_DEFAULT_TEXT;
    document.body.prepend(banner);
}

async function initialize() {
    await loadComponent('/pub/pages/header.html', 'header-placeholder');
    await loadComponent('/pub/pages/footer.html', 'footer-placeholder');
    const bookingConfig = await fetchBookingConfig();
    maybeInjectBookingNav(bookingConfig);
    maybeShowBookingModuleQr(bookingConfig);
    maybeShowDevModeBanner(bookingConfig);

    // Wait for DOM to be ready
    setTimeout(() => {
        handleFlexibleMenu();

        // Function to adjust submenu position based on viewport
        function adjustSubmenuPosition() {
            const menuItems = document.querySelectorAll('.navbar-list > li');
            
            menuItems.forEach(item => {
                const submenu = item.querySelector(':scope > ul');
                if (submenu) {
                    // Remove existing position class
                    submenu.classList.remove('align-left', 'align-right');
                    
                    // Force a reflow to get accurate position while keeping it invisible
                    submenu.style.visibility = 'hidden';
                    submenu.style.display = 'block';
                    const rect = submenu.getBoundingClientRect();
                    submenu.style.visibility = '';
                    submenu.style.display = '';
                    
                    // Check if submenu goes beyond right edge of viewport
                    if (rect.right > window.innerWidth) {
                        // Align to the left to keep it on screen
                        submenu.classList.add('align-left');
                    } else {
                        // Default alignment to the right
                        submenu.classList.add('align-right');
                    }
                }
            });
        }
        
        // Adjust on hover for desktop
        document.querySelectorAll('.navbar-list > li').forEach(item => {
            item.addEventListener('mouseenter', adjustSubmenuPosition);
        });
        
        // Adjust on window resize
        window.addEventListener('resize', adjustSubmenuPosition);

        // Menu toggle functionality
        const menuButton = document.querySelector('.menu-button');
        const navbar = document.querySelector('.navbar');
        
        if (menuButton) {
            menuButton.addEventListener('click', function(e) {
                e.stopPropagation();
                navbar.classList.toggle('active');
                document.body.style.overflow = navbar.classList.contains('active') ? 'hidden' : '';
            });
        }

        // Handle more-menu toggle using event delegation
        document.addEventListener('click', function(e) {
            // Check if click is on more-menu button
            const moreMenuLink = e.target.closest('.navbar-list > li.more-menu > a');
            if (moreMenuLink) {
                e.preventDefault();
                e.stopPropagation();
                
                const moreMenu = moreMenuLink.closest('.navbar-list > li.more-menu');
                moreMenu.classList.toggle('active');
                return;
            }
            
            // Check if click is inside more-menu dropdown (don't close on dropdown item clicks)
            if (e.target.closest('.more-menu-dropdown')) {
                return;
            }
            
            // Handle submenu clicks on mobile
            const navbarList = document.querySelector('.navbar-list');
            if (!navbarList || !navbarList.contains(e.target)) return;
            
            // Find the closest <a> tag that is a direct child of an <li>
            let link = e.target.closest('a');
            if (!link) return;
            
            // Check if this is a submenu link (inside a ul)
            const isSubmenuLink = link.closest('.navbar-list > li > ul');
            
            // If it's a submenu link, allow normal navigation
            if (isSubmenuLink) {
                return;
            }
            
            let menuItem = link.closest('.navbar-list > li');
            if (!menuItem || menuItem.classList.contains('more-menu')) return;
            
            const submenu = menuItem.querySelector(':scope > ul');
            if (!submenu) return;
            
            // Only handle on mobile
            if (window.innerWidth <= 768) {
                e.preventDefault();
                e.stopPropagation();
                
                // Close all other submenus
                document.querySelectorAll('.navbar-list > li.active').forEach(item => {
                    if (item !== menuItem) {
                        item.classList.remove('active');
                    }
                });
                
                // Toggle current submenu
                menuItem.classList.toggle('active');
            }
        });

        // Set active class based on current URL (for page navigation)
        const currentPath = window.location.pathname;
        const currentPathWithoutSlash = currentPath.endsWith('/') ? currentPath.slice(0, -1) : currentPath;
        
        // Extract filename from current path for comparison
        const currentFilename = currentPath.split('/').pop() || 'index.html';
        
        // Don't set active state on coming-soon page
        if (!currentPathWithoutSlash.includes('coming-soon')) {
            document.querySelectorAll('.navbar-list li a').forEach(link => {
                const href = link.getAttribute('href');
                const hrefWithoutSlash = href.endsWith('/') ? href.slice(0, -1) : href;
                
                // Extract filename from href for comparison
                const hrefFilename = href.split('/').pop();
                
                // Check for exact path match OR filename match (handles both /page.html and /pub/pages/page.html)
                const isMatch = href !== '#' && (
                    hrefWithoutSlash === currentPathWithoutSlash || 
                    (hrefFilename && hrefFilename === currentFilename) ||
                    (hrefWithoutSlash === '/' && currentPathWithoutSlash === '')
                );
                
                if (isMatch) {
                    link.parentElement.classList.add('active');

                    // Find parent menu item and add active class
                    const parentLi = link.parentElement.closest('ul')?.closest('li');
                    if (parentLi) {
                        parentLi.classList.add('active');
                    }
                }
            });
        }

        // Close menu when clicking outside
        document.addEventListener('click', function(e) {
            const navbar = document.querySelector('.navbar');
            const moreMenu = document.querySelector('.navbar-list > li.more-menu');
            
            // Close more-menu if clicking outside of it
            if (moreMenu && !moreMenu.contains(e.target)) {
                moreMenu.classList.remove('active');
            }
            
            // Close hamburger menu if clicking outside navbar
            if (navbar && !navbar.contains(e.target)) {
                navbar.classList.remove('active');
                document.body.style.overflow = '';
            }
        });

        // Close menu on window resize
        window.addEventListener('resize', function() {
            if (window.innerWidth > 768) {
                const navbar = document.querySelector('.navbar');
                if (navbar) {
                    navbar.classList.remove('active');
                    document.body.style.overflow = '';
                }
            }
        });
    }, 100);
}

initialize();