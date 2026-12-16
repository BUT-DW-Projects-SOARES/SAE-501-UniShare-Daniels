import { initBookingRecipients } from './calendar/recipients.js';
import { initCarousels } from './calendar/carousels.js';
import { initProposal } from './calendar/proposal.js';

export function initCalendar(signal) {
    initBookingRecipients(signal);
    initCarousels(signal);
    initProposal(signal);
}
