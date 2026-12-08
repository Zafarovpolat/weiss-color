/* global jQuery, weissCdek */
(function ($) {
  'use strict';
  var form = document.getElementById('checkout-form');
  var status = document.getElementById('weiss-cdek-status');
  if (!form || !status) return;
  var timer;
  var sequence = 0;
  var ready = false;
  var desired = '';
  var address = form.querySelector('.form-card--address');
  var delivery = document.getElementById('delivery-value');
  var total = document.querySelector('.checkout-total dd');
  var button = document.querySelector('.checkout-actions__submit');
  var chain = Promise.resolve();

  function field(name) { return form.elements.namedItem(name); }
  function val(name) { var input = field(name); return input ? input.value.trim() : ''; }
  function checked() { return form.querySelector('#weiss-cdek-rates input:checked'); }
  function requires(input, required) {
    if (!input) return;
    input.required = required;
    input.setAttribute('aria-required', String(required));
  }
  function readiness() {
    var rate = checked();
    var pickup = rate && rate.value.split(':')[0] === 'local_pickup';
    var office = rate && rate.dataset.office === 'yes';
    address.removeAttribute('data-optional');
    requires(field('billing_city'), !pickup);
    requires(field('billing_state'), !pickup);
    requires(field('billing_address_1'), !pickup && !office);
    requires(field('weiss_house'), !pickup && !office);
    var ok = !!(ready && rate && (!office || val('office_code')));
    if (button) button.disabled = !ok;
    return ok;
  }
  window.weissCdekReady = readiness;

  function replace(selector, html) {
    var node = document.querySelector(selector);
    if (node && typeof html === 'string') node.outerHTML = html;
  }
  function displayText(node, html) {
    if (node && typeof html === 'string') {
      node.textContent = new DOMParser().parseFromString(html, 'text/html').body.textContent.trim();
    }
  }
  function payload() {
    var p = new URLSearchParams();
    var city = val('billing_city');
    var street = val('billing_address_1');
    var house = val('weiss_house');
    var values = {country: 'RU', state: val('billing_state'), city: city,
      postcode: val('billing_postcode'), address: street, address_2: house};
    Object.keys(values).forEach(function (key) {
      p.set(key, values[key]); p.set('s_' + key, values[key]);
    });
    p.set('post_data', new URLSearchParams({billing_country: 'RU', billing_state: values.state, billing_city: city, billing_postcode: values.postcode}).toString());
    p.set('security', weissCdek.nonce);
    p.set('has_full_address', city ? '1' : '0');
    if (desired) p.set('shipping_method[0]', desired);
    return p;
  }
  function schedule() {
    var id = ++sequence;
    ready = false;
    readiness();
    clearTimeout(timer);
    status.textContent = 'Уточняем варианты доставки…';
    if (delivery) delivery.textContent = 'Уточняется';
    if (total) total.textContent = 'Уточняется';
    timer = setTimeout(function () {
      var body = payload();
      chain = chain.then(function () {
        if (id !== sequence) return null;
        return fetch(weissCdek.endpoint, {method: 'POST', body: body, credentials: 'same-origin'})
          .then(function (response) { if (!response.ok) throw Error('delivery'); return response.json(); })
          .then(function (data) {
            if (id !== sequence) return;
            var fragments = data.fragments;
            if (!fragments || data.reload || data.has_errors) throw Error('delivery');
            replace('#weiss-cdek-rates', fragments['#weiss-cdek-rates']);
            replace('#weiss-cdek-office', fragments['#weiss-cdek-office']);
            var rate = checked();
            if (desired && (!rate || rate.value !== desired)) {
              if (rate) rate.checked = false;
              status.textContent = 'Этот способ доставки недоступен. Выберите другой.';
            } else if (!rate) {
              status.textContent = 'Нет доступных способов доставки.';
            } else {
              desired = rate.value;
              ready = true;
              displayText(delivery, fragments.weiss_cdek_shipping);
              displayText(total, fragments.weiss_cdek_total);
              status.textContent = rate.dataset.office === 'yes' && !val('office_code') ? 'Выберите пункт выдачи СДЭК.' : '';
            }
            readiness();
            $(document.body).trigger('updated_checkout', [data]);
          });
      }).catch(function () {
        if (id !== sequence) return;
        status.textContent = 'Не удалось рассчитать доставку. Уточните адрес или обновите страницу.';
        readiness();
      });
    }, 300);
  }
  form.addEventListener('change', function (event) {
    if (event.target.matches('#weiss-cdek-rates input')) {
      desired = event.target.value;
      schedule();
    }
  });
  form.addEventListener('input', function (event) {
    if (['billing_city', 'billing_state', 'billing_postcode', 'billing_address_1', 'weiss_house'].indexOf(event.target.name) !== -1) schedule();
  });
  $(document.body).on('update_checkout.weissCdek', schedule);
  schedule();
})(jQuery);
