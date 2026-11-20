

import Alpine from 'alpinejs';
import { enableAllTabIndents } from './tab-indent';
import { enableMoneyInputs } from './money-input';

window.Alpine = Alpine;

Alpine.start();

enableAllTabIndents();
enableMoneyInputs();
