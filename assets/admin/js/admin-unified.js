/* assets/admin.js */
(function($){
  'use strict';

  var BASE = 'woocommerce_easytransac-unified_';

  var MODULES = [
    { key:'card', toggle:'#'+BASE+'enable_card', btn:'#et-tabbtn-card', panel:'#et-tab-card' },
    { key:'sepa', toggle:'#'+BASE+'enable_sepa', btn:'#et-tabbtn-sepa', panel:'#et-tab-sepa' },
    { key:'pbb',  toggle:'#'+BASE+'enable_pbb',  btn:'#et-tabbtn-pbb',  panel:'#et-tab-pbb'  }
  ];

  var ADV_TOGGLE  = '#'+BASE+'show_advanced_cc';
  var ADV_SECTION = '.et-section.et-advanced';

  /** ---------- utils ---------- */
  function row(field){
    var $el = $('#'+BASE+field);
    return $el.length ? $el.closest('tr') : $('tr#'+BASE+field);
  }

  /** -------- Switches (checkbox) propres -------- */
  function enhanceSwitches(){
    var ids = [
      BASE+'enable_card',
      BASE+'enable_sepa',
      BASE+'enable_pbb',
      BASE+'show_advanced_cc',
      BASE+'oneclick_card',
      BASE+'apple_pay',
      BASE+'google_pay',
      BASE+'oneclick_sepa',
      BASE+'oneclick_pbb',
      BASE+'disable_stock',
      BASE+'debug_mode'
    ];

    ids.forEach(function(id){
      var $cb = $('#'+id);
      if (!$cb.length) return;
      if ($cb.data('et-switchified')) return;

      $cb.addClass('et-switch-input').data('et-switchified', true);
      if (!$cb.next('.et-switch-ui').length){
        $cb.after('<span class="et-switch-ui" aria-hidden="true"></span>');
      }
      var $label = $cb.closest('td').find('label[for="'+id+'"]').first();
      if ($label.length) $label.addClass('et-switch-label');
    });
  }

  /** -------- Gestion onglets -------- */
  function activateTab(slug){
    var $btn   = $('.et-tab[data-tab="'+slug+'"]');
    var $panel = $('#et-tab-'+slug);
    if (!$btn.length || !$panel.length) return;

    $('.et-tab').removeClass('is-active').attr('aria-selected','false');
    $btn.addClass('is-active').attr('aria-selected','true');

    $('.et-tabpanel').removeClass('is-active').attr('hidden', true);
    $panel.addClass('is-active').attr('hidden', false);

    if (history.replaceState) {
      history.replaceState(null, '', location.pathname + location.search + '#' + slug);
    }
  }

  function bindTabs(){
    $(document).on('click', '.et-tab', function(e){
      e.preventDefault(); e.stopPropagation();
      var slug = $(this).data('tab');
      activateTab(slug);
    });

    var hash = (location.hash||'').slice(1);
    if (hash && $('#et-tab-'+hash).length){
      activateTab(hash);
    } else {
      $('.et-tabpanel').not('.is-active').attr('hidden', true);
    }
  }

  /** -------- Lecture seule quand module désactivé -------- */
  function lockPanel(slug, lock){
    var $panel = $('#et-tab-'+slug);
    if (!$panel.length) return;

    $panel.toggleClass('et-locked', !!lock)
          .attr('aria-disabled', !!lock);

    var $body = $panel.find('.et-card__body');
    if (!$body.length) $body = $panel;

    if (lock) {
      if (!$panel.find('.et-readonly-overlay').length){
        $body.append('<div class="et-readonly-overlay" aria-hidden="true"></div>');
      }
      $panel.find('input[type="text"], input[type="email"], input[type="url"], input[type="number"], input[type="tel"], input[type="password"], textarea')
            .prop('readOnly', true)
            .attr('aria-readonly', 'true');
    } else {
      $panel.find('.et-readonly-overlay').remove();
      $panel.find('input[type="text"], input[type="email"], input[type="url"], input[type="number"], input[type="tel"], input[type="password"], textarea')
            .prop('readOnly', false)
            .removeAttr('aria-readonly');
    }
  }

  function syncModuleStates(){
    MODULES.forEach(function(m){
      var $t = $(m.toggle);
      var on = $t.length ? $t.is(':checked') : true;

      $(m.btn).toggleClass('is-disabled', !on);
      $(m.panel).toggleClass('is-disabled', !on);

      lockPanel(m.key, !on);
    });
  }

  /** -------- Advanced inline sous le toggle -------- */
  function placeAdvancedInline(){
    var $sec = $(ADV_SECTION);
    if (!$sec.length || $sec.data('inline')) return;

    var $anchor = row('show_advanced_cc');
    if (!$anchor.length) return;

    // Crée une <tr> juste sous le toggle, et y déplace la section Advanced
    var $tr = $('<tr class="et-inline-row et-inline-advanced"><td colspan="2"></td></tr>');
    $tr.find('td').append($sec);
    $anchor.after($tr);
    $sec.data('inline', true);
  }

  function bindAdvancedVisibility(){
    var $t = $(ADV_TOGGLE);
    if (!$t.length) return;

    function sync(){
      // on montre/cache la ligne inline (pas la section originale)
      $('.et-inline-row.et-inline-advanced').toggle( $t.is(':checked') );
    }
    $t.on('change', sync);
    sync();
  }

  function bindDropinOneclickWarning(){
    var $integration = $('#'+BASE+'card_integration');
    var $oneclick = $('#'+BASE+'oneclick_card');
    var $warning = $('.et-dropin-oneclick-warning');

    if (!$integration.length || !$oneclick.length || !$warning.length) return;

    function sync(){
      var show = $integration.val() === 'dropin' && $oneclick.is(':checked');
      $warning.prop('hidden', !show).toggle(show);
    }

    $integration.on('change', sync);
    $oneclick.on('change', sync);
    sync();
  }

  function bindDropinWalletsNotice(){
    var $integration = $('#'+BASE+'card_integration');
    var $applePay = $('#'+BASE+'apple_pay');
    var $googlePay = $('#'+BASE+'google_pay');
    var $notice = $('.et-dropin-wallets-notice');

    if (!$integration.length || !$notice.length) return;

    function sync(){
      var hasWallet = ($applePay.length && $applePay.is(':checked')) || ($googlePay.length && $googlePay.is(':checked'));
      var show = $integration.val() === 'dropin' && hasWallet;
      $notice.prop('hidden', !show).toggle(show);
    }

    $integration.on('change', sync);
    $applePay.on('change', sync);
    $googlePay.on('change', sync);
    sync();
  }

  function bindCardIntegrationFields(){
    var $integration = $('#'+BASE+'card_integration');
    if (!$integration.length) return;

    function sync(){
      var isDropin = $integration.val() === 'dropin';
      row('card_environment').toggle(isDropin);
      row('apple_pay').toggle(isDropin);
      row('google_pay').toggle(isDropin);
    }

    $integration.on('change', sync);
    sync();
  }

  $(function(){
    enhanceSwitches();
    bindTabs();
    syncModuleStates();

    // Advanced : on place puis on toggle
    placeAdvancedInline();
    bindAdvancedVisibility();
    bindDropinOneclickWarning();
    bindDropinWalletsNotice();
    bindCardIntegrationFields();

    // re-sync modules sur changement
    $(document).on('change', MODULES.map(function(m){ return m.toggle; }).join(','), syncModuleStates);
  });
document.addEventListener('click', function(e){
    const btn = e.target.closest('.et-copy');
    if(!btn) return;
    const target = btn.getAttribute('data-target');
    const codeEl = document.querySelector(target);
    if(!codeEl) return;

    const text = codeEl.textContent.trim();

    // Try modern API
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(()=>showNotice(btn));
    } else {
        // Fallback
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'absolute';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch(e){}
        document.body.removeChild(ta);
        showNotice(btn);
    }

    function showNotice(btnEl) {
        // Supprime ancienne notice si elle existe
        let old = btnEl.parentNode.querySelector('.et-copy-notice');
        if (old) old.remove();

        // Crée la notice locale
        const notice = document.createElement('div');
        notice.className = 'et-copy-notice';
        notice.style.marginTop = '8px';
        notice.style.padding = '6px 10px';
        notice.style.background = '#dff0d8';
        notice.style.border = '1px solid #c3e6cb';
        notice.style.color = '#155724';
        notice.style.borderRadius = '4px';
        notice.textContent = "✔";

        // Ajoute juste après le bouton
        btnEl.insertAdjacentElement('afterend', notice);

        // Auto-disparition après 3 secondes
        setTimeout(function(){ 
            if (notice && notice.parentNode) {
                notice.parentNode.removeChild(notice);
            }
        }, 3000);
    }
});
})(jQuery);
