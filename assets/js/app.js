import '../css/app.scss';
import '@fontsource/open-sans/latin-400.css';
import '@fontsource/open-sans/latin-ext-400.css';
import '@fontsource/open-sans/latin-700.css';
import '@fontsource/open-sans/latin-ext-700.css';
import '@fontsource/montserrat-alternates/latin-700.css';
import '@fontsource/montserrat-alternates/latin-ext-700.css';
import './stimulus';

//Shared JS
import $ from 'jquery';
import 'bootstrap';

import 'mark.js';
import 'mark.js/dist/jquery.mark.js';

import './modules/sentry/sentry.js';
import './modules/adminDataTable/jquery.adminDataTable.js';
import './modules/dateTimePicker/jquery.dateTimePicker.js';
import { German } from "flatpickr/dist/l10n/de.js"
import 'lightbox2';

const cfi = require('bs-custom-file-input');

import './modules/confirmModal/confirmModal.js';
import './site/poll.js';

$(document).ready(function () {
    cfi.init();
    $('.datetimepicker').DateTimePicker();
    $('.datepicker').flatpickr({
        altInput: true,
        altFormat: "d.m.Y",
        dateFormat: "Y-m-d",
        locale: German
    }
    );
    $('.datatable').AdminDataTable();

    setTimeout(function () {
        $('.alert-flash-msg').alert('close');
    }, 6500);

    $('.modal').on('shown.bs.modal', function() {
        $(this).find('[autofocus]').focus();
    });

});

window.onscroll = function(e) { 
    if (this.scrollY > 0) {
      $('#main-nav').addClass('navbar-bg');
    }
    else {
      $('#main-nav').removeClass('navbar-bg');
    }
};