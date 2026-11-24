import { initWebPush } from '../features/web-push.js';
import { Controller } from '@hotwired/stimulus';
import { initCalendar } from '../features/calendar.js';
import { initShell } from '../core/app-shell.js';
import { initToasts } from '../features/toasts.js';
import { initDisclosures } from '../features/disclosures.js';

export default class extends Controller {
    connect() {
        this.listeners = new AbortController();
        const { signal } = this.listeners;
        initShell(signal);
        initCalendar(signal);
        initDisclosures(signal);
        initToasts(signal);
        initWebPush(signal);
    }

    disconnect() {
        this.listeners.abort();
    }
}
