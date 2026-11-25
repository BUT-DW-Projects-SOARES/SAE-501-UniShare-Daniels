import 'bootstrap/dist/css/bootstrap.min.css';
import '../styles/bootstrap-iut.css';
import '../styles/unistra-font.css';
import '../styles/unistra-symbol.css';
import '../styles/style.css';
import { startStimulusApp } from '@symfony/stimulus-bundle';
import { config } from '@hotwired/turbo';
import { confirmAction } from './features/confirmations.js';
import { preserveCalendarScroll } from './features/calendar.js';

config.forms.confirm = confirmAction;
preserveCalendarScroll();

startStimulusApp();
