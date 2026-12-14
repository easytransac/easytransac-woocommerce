// assets/js/oneclick-unified.js
(function ($) {
  function esc(value) {
    return $('<div>').text(value == null ? '' : String(value)).html();
  }

  $(document).on('et_oneclick_boot', function(e, cfg){
    var $mount = cfg.mount || $('.et-oc-list');
    // ⬇️ Utiliser ET_ONECLICK localisé (fallbacks conservés)
    var i18n = (window.ET_ONECLICK && window.ET_ONECLICK.i18n) || {};
    $mount.empty().append('<div class="et-oc-loading">'+ (i18n.loading || 'Loading...') +'</div>');
    $.get(cfg.listUrl)
      .done(function(resp){
        if (typeof resp === 'string' && resp.trim().charAt(0) === '<') {
          $mount.html(resp);
        } else {
          var items = Array.isArray(resp) ? resp : (resp.cards || resp.packet || []);
          if(!items.length){ $mount.html('<em>No saved cards</em>'); return; }
          var html = '<div class="et-oc-select-wrap">' +
            '<select class="et-oc-select" name="et_oc_alias">' +
            '<option value="">' + esc(i18n.new || 'Use a new card') + '</option>';
          items.forEach(function(c){
            var alias  = c.alias || c.Alias || '';
            var masked = c.masked || c.CardNumber || '**** **** ****';
            var exp    = c.exp || ((c.Month && c.Year) ? (c.Month + '/' + String(c.Year).slice(-2)) : '');
            var label = masked + (exp ? ' · ' + exp : '');
            html += '<option value="' + esc(alias) + '">' + esc(label) + '</option>';
          });
          html += '</select></div>';
          $mount.html(html);
        }
      })
      .fail(function(){
        $mount.html('<em>Failed to load saved cards</em>');
      });
  });

  $(document).on('change', 'input[name="et_oc_alias"], select[name="et_oc_alias"]', function(){
    var alias = $(this).val() || null;
      $(document).trigger('et_oneclick_pick', [alias]);
      $(document).trigger('et_oneclick_selected', [{ alias: alias }]);
  });
})(jQuery);
