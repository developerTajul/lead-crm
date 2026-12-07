(function () {
    'use strict';

    var COOKIE_NAME = 'leadcrm_attr';
    var COOKIE_DAYS = 30;
    var TRACK_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'gclid', 'fbclid'];

    function getCookie(name) {
        var match = document.cookie.match(new RegExp('(^| )' + name + '=([^;]+)'));
        if (!match) return null;
        try {
            return JSON.parse(decodeURIComponent(match[2]));
        } catch (e) {
            return null;
        }
    }

    function setCookie(name, value, days) {
        var expires = '';
        if (days) {
            var date = new Date();
            date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
            expires = '; expires=' + date.toUTCString();
        }
        var secure = window.location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = name + '=' + encodeURIComponent(JSON.stringify(value)) + expires + '; path=/; SameSite=Lax' + secure;
    }

    function getCurrentTouch() {
        var params = new URLSearchParams(window.location.search);
        var touch = {};
        var hasTrackedParam = false;

        TRACK_KEYS.forEach(function (key) {
            var val = params.get(key);
            if (val && val.trim() !== '') {
                touch[key] = val.trim();
                hasTrackedParam = true;
            }
        });

        // যদি URL-এ কোনো UTM না থাকে, তবে Referrer চেক করব (Organic ট্রাফিকের জন্য)
        if (!hasTrackedParam && document.referrer) {
            try {
                var refUrl = new URL(document.referrer);
                if (refUrl.hostname !== window.location.hostname) {
                    touch.utm_source = refUrl.hostname.replace(/^www\./, '');
                    touch.utm_medium = 'organic';
                    hasTrackedParam = true;
                }
            } catch (e) {}
        }

        if (!hasTrackedParam) {
            return null;
        }

        touch.landing_page = window.location.origin + window.location.pathname;
        touch.timestamp = new Date().toISOString();
        return touch;
    }

    function trackAttribution() {
        var existing = getCookie(COOKIE_NAME) || {};
        var currentTouch = getCurrentTouch();

        // একদম প্রথম ভিজিট হলে এবং কোনো UTM/Referrer না থাকলে Direct হিসেবে সেট হবে
        if (!existing.first_touch) {
            existing.first_touch = currentTouch || {
                utm_source: 'direct',
                utm_medium: 'none',
                landing_page: window.location.origin + window.location.pathname,
                timestamp: new Date().toISOString()
            };
        }

        // নতুন কোনো ক্যাম্পেইন বা সোর্স নিয়ে এলে শুধু last_touch আপডেট হবে
        if (currentTouch) {
            existing.last_touch = currentTouch;
        } else if (!existing.last_touch) {
            existing.last_touch = existing.first_touch;
        }

        setCookie(COOKIE_NAME, existing, COOKIE_DAYS);
        return existing;
    }

    // Contact Form 7 ফর্মে অটোমেটিক হিডেন ফিল্ড ইনজেক্ট করা
    function attachToForms(attrData) {
        var forms = document.querySelectorAll('form.wpcf7-form');
        forms.forEach(function (form) {
            var input = form.querySelector('input[name="leadcrm_attribution"]');
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'leadcrm_attribution';
                form.appendChild(input);
            }
            input.value = JSON.stringify(attrData);
        });
    }

    // পেজ লোড হওয়ার সাথে সাথেই ট্র্যাকিং রান করা
    var attributionData = trackAttribution();

    // গ্লোবালি উন্মুক্ত রাখা যাতে আপনার AI Chatbot JS সহজেই এটি পড়তে পারে
    window.leadcrmGetAttribution = function () {
        return getCookie(COOKIE_NAME) || attributionData;
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            attachToForms(attributionData);
        });
    } else {
        attachToForms(attributionData);
    }
})();