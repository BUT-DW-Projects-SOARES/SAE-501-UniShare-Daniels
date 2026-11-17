import '@hotwired/turbo';
import { initShell } from './core/app-shell.js';
import { initCovoiturage } from './features/covoiturage.js';
import '../styles/style.css';

let listeners;
document.addEventListener('turbo:load', () => {
  listeners?.abort();
  listeners = new AbortController();
  const { signal } = listeners;
  initShell(signal);
  if (document.querySelector('#calendar, #trips, #account')) initCovoiturage(signal);
});
