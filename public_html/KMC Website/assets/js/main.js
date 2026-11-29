document.documentElement.classList.add('js');

document.addEventListener('DOMContentLoaded', () => {
  const preloader = document.getElementById('page-preloader');
  if (preloader) {
    window.addEventListener('load', () => {
      setTimeout(() => {
        preloader.classList.add('fade-out');
      }, 350);
    });
    setTimeout(() => {
      if (!preloader.classList.contains('fade-out')) {
        preloader.classList.add('fade-out');
      }
    }, 1800);
  }

  const header = document.querySelector('.site-header');
  const backToTopBtn = document.getElementById('backToTop');

  window.addEventListener('scroll', () => {
    const scrollPos = window.scrollY;
    if (header) {
      if (scrollPos > 60) {
        header.classList.add('scrolled');
      } else {
        header.classList.remove('scrolled');
      }
    }

    if (backToTopBtn) {
      if (scrollPos > 400) {
        backToTopBtn.classList.add('visible');
      } else {
        backToTopBtn.classList.remove('visible');
      }
    }
  }, { passive: true });

  if (backToTopBtn) {
    backToTopBtn.addEventListener('click', (e) => {
      e.preventDefault();
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
  }

  // --- Sliding Gold Nav Indicator & ScrollSpy ---
  const navLinksContainer = document.querySelector('.nav-links');
  const navLinks = document.querySelectorAll('.nav-links .nav-link');

  if (navLinksContainer && navLinks.length > 0) {
    let indicator = navLinksContainer.querySelector('.nav-indicator');
    if (!indicator) {
      indicator = document.createElement('span');
      indicator.className = 'nav-indicator';
      navLinksContainer.appendChild(indicator);
    }

    function moveIndicatorTo(link) {
      if (!link || !indicator || !navLinksContainer) return;
      const containerRect = navLinksContainer.getBoundingClientRect();
      const linkRect = link.getBoundingClientRect();
      const offsetLeft = linkRect.left - containerRect.left;
      const width = linkRect.width;

      indicator.style.width = `${width}px`;
      indicator.style.transform = `translateX(${offsetLeft}px)`;
      indicator.style.opacity = '1';
    }

    // Set initial position on active link
    const initialActive = navLinksContainer.querySelector('.nav-link.active') || navLinks[0];
    if (initialActive) {
      setTimeout(() => moveIndicatorTo(initialActive), 120);
    }

    // Move on click
    navLinks.forEach(link => {
      link.addEventListener('click', () => {
        navLinks.forEach(l => l.classList.remove('active'));
        link.classList.add('active');
        moveIndicatorTo(link);
      });
    });

    // Move on resize
    window.addEventListener('resize', () => {
      const active = navLinksContainer.querySelector('.nav-link.active');
      if (active) moveIndicatorTo(active);
    }, { passive: true });

    // ScrollSpy: Track sections when scrolled down
    const trackedSections = Array.from(navLinks).map(link => {
      const href = link.getAttribute('href');
      if (href && href.startsWith('#')) {
        const sec = document.querySelector(href);
        return sec ? { link, sec } : null;
      }
      return null;
    }).filter(Boolean);

    let scrollTicking = false;
    function updateScrollSpy() {
      const scrollY = window.scrollY;
      const headerOffset = 180;
      let currentItem = null;

      // Bottom of page check (activate Contact)
      if ((window.innerHeight + scrollY) >= document.documentElement.scrollHeight - 60) {
        currentItem = trackedSections[trackedSections.length - 1];
      } else {
        for (let i = trackedSections.length - 1; i >= 0; i--) {
          const top = trackedSections[i].sec.offsetTop - headerOffset;
          if (scrollY >= top) {
            currentItem = trackedSections[i];
            break;
          }
        }
        if (!currentItem && trackedSections.length > 0) {
          currentItem = trackedSections[0];
        }
      }

      if (currentItem && !currentItem.link.classList.contains('active')) {
        navLinks.forEach(l => l.classList.remove('active'));
        currentItem.link.classList.add('active');
        moveIndicatorTo(currentItem.link);
      }
      scrollTicking = false;
    }

    window.addEventListener('scroll', () => {
      if (!scrollTicking) {
        window.requestAnimationFrame(updateScrollSpy);
        scrollTicking = true;
      }
    }, { passive: true });
  }

  const mobileMenuBtn = document.getElementById('mobileMenuBtn');
  const mobileDrawer = document.getElementById('mobileDrawer');
  const drawerBackdrop = document.getElementById('drawerBackdrop');
  const mobileDrawerClose = document.getElementById('mobileDrawerClose');
  const mobileNavLinks = document.querySelectorAll('.mobile-nav-link');

  function openDrawer() {
    if (mobileDrawer) {
      mobileDrawer.classList.add('open');
      if (drawerBackdrop) drawerBackdrop.classList.add('active');
      document.body.style.overflow = 'hidden';
    }
  }

  function closeDrawer() {
    if (mobileDrawer) {
      mobileDrawer.classList.remove('open');
      if (drawerBackdrop) drawerBackdrop.classList.remove('active');
      document.body.style.overflow = '';
    }
  }

  if (mobileMenuBtn) {
    mobileMenuBtn.addEventListener('click', openDrawer);
  }
  if (mobileDrawerClose) {
    mobileDrawerClose.addEventListener('click', closeDrawer);
  }
  if (drawerBackdrop) {
    drawerBackdrop.addEventListener('click', closeDrawer);
  }
  mobileNavLinks.forEach(link => {
    link.addEventListener('click', closeDrawer);
  });

  document.addEventListener('click', (e) => {
    if (mobileDrawer && mobileDrawer.classList.contains('open')) {
      if (!mobileDrawer.contains(e.target) && !mobileMenuBtn.contains(e.target)) {
        closeDrawer();
      }
    }
  });

  const revealElements = document.querySelectorAll('.reveal, .reveal-left, .reveal-right, .reveal-zoom');
  revealElements.forEach((el, index) => {
    el.style.setProperty('--reveal-delay', `${(index % 4) * 90}ms`);
  });

  if ('IntersectionObserver' in window) {
    const revealObserver = new IntersectionObserver((entries, observer) => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          entry.target.classList.add('revealed');
          observer.unobserve(entry.target);
        }
      });
    }, {
      root: null,
      threshold: 0.08,
      rootMargin: '0px 0px -20px 0px'
    });

    revealElements.forEach(el => revealObserver.observe(el));
  } else {
    revealElements.forEach(el => el.classList.add('revealed'));
  }

  const counters = document.querySelectorAll('.stat-counter');
  let animatedCounters = false;

  function runCounters() {
    counters.forEach(counter => {
      const target = parseInt(counter.getAttribute('data-target'), 10) || 0;
      const prefix = counter.getAttribute('data-prefix') || '';
      const suffix = counter.getAttribute('data-suffix') || '';
      const duration = 1800;
      const stepTime = 25;
      const steps = duration / stepTime;
      const increment = target / steps;
      let current = 0;
      counter.textContent = prefix + '0' + suffix;

      const timer = setInterval(() => {
        current += increment;
        if (current >= target) {
          counter.textContent = prefix + target + suffix;
          clearInterval(timer);
        } else {
          counter.textContent = prefix + Math.floor(current) + suffix;
        }
      }, stepTime);
    });
  }

  if (counters.length > 0 && 'IntersectionObserver' in window) {
    const counterSection = document.querySelector('.hero-stats-row') || counters[0];
    const counterObserver = new IntersectionObserver((entries) => {
      if (entries[0].isIntersecting && !animatedCounters) {
        animatedCounters = true;
        runCounters();
      }
    }, { threshold: 0.15 });
    counterObserver.observe(counterSection);
  } else if (counters.length > 0) {
    runCounters();
  }

  const tabButtons = document.querySelectorAll('.tab-btn');
  const serviceCards = document.querySelectorAll('.service-card');

  tabButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      tabButtons.forEach(b => b.classList.remove('active'));
      btn.classList.add('active');

      const filter = btn.getAttribute('data-filter');

      serviceCards.forEach(card => {
        const category = card.getAttribute('data-category');
        if (filter === 'all' || category === filter) {
          card.style.display = 'flex';
          setTimeout(() => {
            card.style.opacity = '1';
            card.style.transform = 'translateY(0)';
          }, 10);
        } else {
          card.style.opacity = '0';
          card.style.transform = 'translateY(15px)';
          setTimeout(() => {
            card.style.display = 'none';
          }, 200);
        }
      });
    });
  });

  const faqItems = document.querySelectorAll('.faq-item');
  faqItems.forEach(item => {
    const questionBtn = item.querySelector('.faq-question');
    const answer = item.querySelector('.faq-answer');

    if (questionBtn && answer) {
      questionBtn.addEventListener('click', () => {
        const isActive = item.classList.contains('active');

        faqItems.forEach(otherItem => {
          otherItem.classList.remove('active');
          const otherAns = otherItem.querySelector('.faq-answer');
          if (otherAns) otherAns.style.maxHeight = null;
        });

        if (!isActive) {
          item.classList.add('active');
          answer.style.maxHeight = answer.scrollHeight + 'px';
        }
      });
    }
  });

  const quoteModal = document.getElementById('quoteModal');
  const openModalBtns = document.querySelectorAll('.trigger-quote-modal');
  const closeModalBtns = document.querySelectorAll('.close-modal-trigger');

  function openModal(defaultService = '') {
    if (quoteModal) {
      if (defaultService) {
        const modalSelect = quoteModal.querySelector('select[name="service"]');
        if (modalSelect) modalSelect.value = defaultService;
      }
      quoteModal.classList.add('active');
      document.body.style.overflow = 'hidden';
    }
  }

  function closeModal() {
    if (quoteModal) {
      quoteModal.classList.remove('active');
      document.body.style.overflow = '';
    }
  }

  openModalBtns.forEach(btn => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      const service = btn.getAttribute('data-service') || '';
      openModal(service);
    });
  });

  closeModalBtns.forEach(btn => {
    btn.addEventListener('click', closeModal);
  });

  if (quoteModal) {
    quoteModal.addEventListener('click', (e) => {
      if (e.target === quoteModal) {
        closeModal();
      }
    });
  }

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      if (quoteModal && quoteModal.classList.contains('active')) {
        closeModal();
      }
      if (loginModal && loginModal.classList.contains('active')) {
        closeLoginModal();
      }
    }
  });

  const loginModal = document.getElementById('inventoryLoginModal');
  const openLoginBtns = document.querySelectorAll('.trigger-login-modal');
  const closeLoginBtns = document.querySelectorAll('.close-login-modal');
  const loginForm = document.getElementById('inventoryLoginForm');
  const loginAlert = document.getElementById('invLoginAlert');
  const invBioBtn = document.getElementById('invBiometricSignInBtn');

  function getOrCreateInvBioDeviceId() {
    try {
      let devId = localStorage.getItem('kmc_bio_device_id');
      if (!devId) {
        const arr = new Uint8Array(16);
        if (window.crypto && window.crypto.getRandomValues) {
          window.crypto.getRandomValues(arr);
          devId = 'dev_' + Array.from(arr).map(b => b.toString(16).padStart(2, '0')).join('');
        } else {
          devId = 'dev_' + Math.random().toString(36).substring(2) + Date.now().toString(36);
        }
        localStorage.setItem('kmc_bio_device_id', devId);
      }
      return devId;
    } catch (e) {
      return 'dev_default';
    }
  }

  function openLoginModal() {
    if (loginModal) {
      closeDrawer();
      const oldTitle = document.getElementById('inventoryLoginTitle');
      if (oldTitle) oldTitle.remove();
      if (loginAlert) loginAlert.style.display = 'none';
      if (window.KMCAndroid || navigator.userAgent.indexOf('KMCInventoryApp') !== -1) {
        document.body.classList.add('is-kmc-apk');
      }
      loginModal.classList.add('active');
      document.body.style.overflow = 'hidden';
      const userInput = document.getElementById('inv_username');
      const passInput = document.getElementById('inv_password');
      const remCheck = document.getElementById('inv_remember_username');
      const devInput = document.getElementById('inv_bio_device_id');
      const bioBtnText = document.getElementById('invBiometricSignInBtnText');
      if (devInput) devInput.value = getOrCreateInvBioDeviceId();
      try {
        const savedUser = localStorage.getItem('kmc_saved_username') || localStorage.getItem('kmc_bio_username');
        if (userInput && !userInput.value && savedUser) {
          userInput.value = savedUser;
          if (remCheck) remCheck.checked = true;
        }
        const bioUser = localStorage.getItem('kmc_bio_username') || savedUser || '';
        const hasBioEnrolled = (window.KMCAndroid && window.KMCAndroid.hasBiometricToken && window.KMCAndroid.hasBiometricToken())
          || (!!localStorage.getItem('kmc_bio_token') && !!localStorage.getItem('kmc_bio_cred_id'));
        const invEnableWrapper = document.getElementById('inv_enable_biometric_wrapper');
        const invEnableBox = document.getElementById('inv_enable_biometric');
        if (hasBioEnrolled) {
          // Remove / hide the 1-time setup checkbox after enrollment
          if (invEnableWrapper) invEnableWrapper.style.setProperty('display', 'none', 'important');
          if (invEnableBox) invEnableBox.checked = false;
          if (invBioBtn) invBioBtn.style.display = 'inline-flex';
          if (bioBtnText && bioUser) bioBtnText.textContent = 'Sign In as ' + bioUser + ' (Biometrics)';
        } else {
          if (invEnableWrapper) invEnableWrapper.style.display = 'flex';
          if (invBioBtn && !window.KMCAndroid && !localStorage.getItem('kmc_bio_cred_id')) {
            invBioBtn.style.display = 'none';
          }
        }
      } catch (e) {}
      // Only auto-focus inputs on desktop screens to prevent mobile soft keyboard from covering buttons
      if (window.innerWidth > 768) {
        if (userInput && userInput.value && passInput) {
          setTimeout(() => passInput.focus(), 100);
        } else if (userInput) {
          setTimeout(() => userInput.focus(), 100);
        }
      }
    }
  }

  // Remove any legacy title on load
  const legacyTitle = document.getElementById('inventoryLoginTitle');
  if (legacyTitle) legacyTitle.remove();

  function closeLoginModal() {
    if (loginModal) {
      loginModal.classList.remove('active');
      document.body.style.overflow = '';
    }
  }

  openLoginBtns.forEach(btn => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      openLoginModal();
    });
  });

  closeLoginBtns.forEach(btn => {
    btn.addEventListener('click', closeLoginModal);
  });

  if (loginModal) {
    loginModal.addEventListener('click', (e) => {
      if (e.target === loginModal) {
        closeLoginModal();
      }
    });
  }

  if (invBioBtn && loginForm) {
    invBioBtn.addEventListener('click', async () => {
      if (loginAlert) loginAlert.style.display = 'none';

      if (window.KMCAndroid && typeof window.KMCAndroid.promptBiometricLogin === 'function') {
        window.onKMCBiometricSuccess = function(username, deviceId, bioToken) {
          const uIn = document.getElementById('inv_username');
          const pIn = document.getElementById('inv_password');
          const bFlag = document.getElementById('inv_biometric_login_flag');
          const dIn = document.getElementById('inv_bio_device_id');
          const tIn = document.getElementById('inv_bio_token_input');
          if (uIn && username) uIn.value = username;
          if (pIn) pIn.removeAttribute('required');
          if (bFlag) bFlag.value = '1';
          if (dIn) dIn.value = deviceId || getOrCreateInvBioDeviceId();
          if (tIn) tIn.value = bioToken || '';
          loginForm.dispatchEvent(new Event('submit', { cancelable: true }));
        };
        window.KMCAndroid.promptBiometricLogin();
        return;
      }

      const savedToken = localStorage.getItem('kmc_bio_token') || '';
      const savedDevice = localStorage.getItem('kmc_bio_device_id') || '';
      const savedUser = localStorage.getItem('kmc_bio_username') || localStorage.getItem('kmc_saved_username') || '';
      const savedCredId = localStorage.getItem('kmc_bio_cred_id') || '';
      if (!savedToken || !savedDevice || (!window.KMCAndroid && !savedCredId)) {
        const enBox = document.getElementById('inv_enable_biometric');
        if (enBox) enBox.checked = true;
        if (loginAlert) {
          loginAlert.className = 'form-alert error';
          loginAlert.textContent = 'To enable Face ID on this iPhone: Enter your Username & Password with "Enable Biometric Login" checked, then tap Sign In once to register your Face ID.';
          loginAlert.style.display = 'block';
        }
        return;
      }

      if (window.PublicKeyCredential && navigator.credentials && navigator.credentials.get) {
        try {
          const challenge = new Uint8Array(32);
          window.crypto.getRandomValues(challenge);
          const getOpts = {
            publicKey: { challenge: challenge, userVerification: 'required', timeout: 45000 }
          };
          if (savedCredId && typeof base64UrlToBuf === 'function') {
            getOpts.publicKey.allowCredentials = [{
              type: 'public-key',
              id: base64UrlToBuf(savedCredId),
              transports: ['internal']
            }];
          }
          await navigator.credentials.get(getOpts);
          const uIn = document.getElementById('inv_username');
          const pIn = document.getElementById('inv_password');
          const bFlag = document.getElementById('inv_biometric_login_flag');
          const dIn = document.getElementById('inv_bio_device_id');
          const tIn = document.getElementById('inv_bio_token_input');
          if (uIn && savedUser) uIn.value = savedUser;
          if (pIn) pIn.removeAttribute('required');
          if (bFlag) bFlag.value = '1';
          if (dIn) dIn.value = savedDevice;
          if (tIn) tIn.value = savedToken;
          loginForm.dispatchEvent(new Event('submit', { cancelable: true }));
          return;
        } catch (err) {
          if (loginAlert) {
            loginAlert.className = 'form-alert error';
            loginAlert.textContent = 'Biometric scan was cancelled or not verified. Please try again.';
            loginAlert.style.display = 'block';
          }
          return;
        }
      }
    });
  }

  if (loginForm) {
    loginForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const submitBtn = loginForm.querySelector('button[type="submit"]');
      const originalHtml = submitBtn ? submitBtn.innerHTML : '<span>Sign In</span>';

      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span>Signing in...</span>';
      }
      if (loginAlert) loginAlert.style.display = 'none';

      try {
        const response = await fetch(loginForm.action, {
          method: 'POST',
          body: new FormData(loginForm),
          headers: {
            'X-Requested-With': 'XMLHttpRequest'
          }
        });
        const result = await response.json();
        if (result.success) {
          try {
            const userInput = document.getElementById('inv_username');
            const remCheck = document.getElementById('inv_remember_username');
            if (remCheck && remCheck.checked && userInput && userInput.value.trim() !== '') {
              localStorage.setItem('kmc_saved_username', userInput.value.trim());
            } else if (!result.biometric) {
              localStorage.removeItem('kmc_saved_username');
            }
            if (result.biometric && result.biometric.biometric_token) {
              localStorage.setItem('kmc_bio_username', result.biometric.username || '');
              localStorage.setItem('kmc_bio_device_id', result.biometric.device_id || '');
              localStorage.setItem('kmc_bio_token', result.biometric.biometric_token || '');
              localStorage.setItem('kmc_saved_username', result.biometric.username || '');
              if (window.KMCAndroid && typeof window.KMCAndroid.saveBiometricCredentials === 'function') {
                window.KMCAndroid.saveBiometricCredentials(
                  result.biometric.username || '',
                  result.biometric.device_id || '',
                  result.biometric.biometric_token || ''
                );
              }
            }
          } catch (err) {}
          window.location.href = result.redirect || 'Inventory System/Tire_Inventory/index.php';
          return;
        } else {
          if (loginAlert) {
            loginAlert.className = 'form-alert error';
            loginAlert.textContent = result.message || 'Incorrect username or password.';
            loginAlert.style.display = 'block';
          }
        }
      } catch (err) {
        loginForm.submit();
        return;
      }

      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalHtml;
      }
    });
  }

  const forms = document.querySelectorAll('form[data-ajax="true"]');
  forms.forEach(form => {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();

      const submitBtn = form.querySelector('button[type="submit"]');
      const alertBox = form.querySelector('.form-alert') || createAlertBox(form);
      const originalBtnHtml = submitBtn ? submitBtn.innerHTML : 'Submit';

      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = `
          <svg style="animation: spin 0.8s linear infinite; width: 18px; height: 18px; fill: currentColor;" viewBox="0 0 24 24">
            <path d="M12 4V2A10 10 0 0 0 2 12h2a8 8 0 0 1 8-8z"/>
          </svg>
          Processing...
        `;
      }

      const formData = new FormData(form);

      try {
        const response = await fetch(form.action || 'contact-handler.php', {
          method: 'POST',
          body: formData,
          headers: {
            'X-Requested-With': 'XMLHttpRequest'
          }
        });

        const result = await response.json();

        alertBox.className = 'form-alert ' + (result.success ? 'success' : 'error');
        alertBox.textContent = result.message || (result.success ? 'Success!' : 'An error occurred.');
        alertBox.style.display = 'block';

        if (result.success) {
          form.reset();
          // If in modal, close after 2.5s
          if (form.closest('#quoteModal')) {
            setTimeout(() => {
              closeModal();
              alertBox.style.display = 'none';
            }, 2500);
          }
        }
      } catch (err) {
        alertBox.className = 'form-alert error';
        alertBox.textContent = 'Submission failed. Please call or message us directly via mobile/Facebook.';
        alertBox.style.display = 'block';
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = originalBtnHtml;
        }
      }
    });
  });

  function createAlertBox(form) {
    const box = document.createElement('div');
    box.className = 'form-alert';
    form.prepend(box);
    return box;
  }
});
