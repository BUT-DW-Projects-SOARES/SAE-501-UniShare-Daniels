import { Controller } from '@hotwired/stimulus';
import { initCalendar } from '../features/calendar.js';
import { initShell } from '../core/app-shell.js';
import { initToasts } from '../features/toasts.js';

export default class extends Controller {
    connect() {
        this.listeners = new AbortController();
        const { signal } = this.listeners;
        initShell(signal);
        initCalendar(signal);
        initToasts(signal);
        document.addEventListener('turbo:before-cache', () => this.listeners.abort(), { signal });
    }

    disconnect() {
        this.listeners.abort();
    }
}
