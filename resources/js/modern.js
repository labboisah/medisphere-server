import './bootstrap';

import Alpine from 'alpinejs';

const hasLivewireScript = Array.from(document.scripts).some((script) =>
    /\/livewire\/livewire(?:\.min)?\.js(?:\?|$)/.test(script.src),
);

if (!window.Livewire && !hasLivewireScript && !window.__medisphereModernAlpineStarted) {
    window.__medisphereModernAlpineStarted = true;
    window.Alpine = window.Alpine || Alpine;
    window.Alpine.start();
}

window.medisphereToast = (message, type = 'success') => {
    window.dispatchEvent(new CustomEvent('medisphere-toast', {
        detail: { message, type },
    }));
};

const registerLivewireToastListener = () => {
    if (!window.Livewire) {
        return;
    }

    window.Livewire.on('toast', (event) => {
        window.medisphereToast(event.message, event.type || 'success');
    });
};

if (window.Livewire) {
    registerLivewireToastListener();
} else {
    document.addEventListener('livewire:init', registerLivewireToastListener, { once: true });
}
