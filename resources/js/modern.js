import './bootstrap';

import Alpine from 'alpinejs';

window.Alpine = window.Alpine || Alpine;

if (!window.__medisphereModernAlpineStarted) {
    window.__medisphereModernAlpineStarted = true;
    Alpine.start();
}

window.medisphereToast = (message, type = 'success') => {
    window.dispatchEvent(new CustomEvent('medisphere-toast', {
        detail: { message, type },
    }));
};

document.addEventListener('livewire:init', () => {
    Livewire.on('toast', (event) => {
        window.medisphereToast(event.message, event.type || 'success');
    });
});
