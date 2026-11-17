import '@hotwired/turbo';
import { initCalendar } from './features/calendar.js';
import { initShell } from './core/app-shell.js';
import { initToasts } from './features/toasts.js';
import '../styles/style.css';

let listeners;
document.addEventListener('turbo:load', () => {
    listeners?.abort();
    listeners = new AbortController();
    const { signal } = listeners;
    initShell(signal);
    initCalendar(signal);
    initToasts(signal);
});
