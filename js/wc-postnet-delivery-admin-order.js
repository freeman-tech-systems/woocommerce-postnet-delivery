/**
 * PostNet order screen: Create Waybill retry, and the Returns & Replacements panel.
 */
jQuery(function($) {
  var params = window.wc_postnet_delivery_order_params || {};
  var i18n = params.i18n || {};

  function notice($target, type, html) {
    $target
      .removeClass('notice-success notice-error')
      .addClass('notice notice-' + type + ' is-dismissible')
      .html('<p>' + html + '</p>')
      .show();
  }

  function post(data) {
    return $.ajax({
      url: params.ajax_url,
      type: 'POST',
      data: $.extend({ nonce: params.nonce }, data)
    });
  }

  /* ---------------------------------------------------------------------
   * Outbound waybill: Create / Retry (pre-existing behaviour)
   * ------------------------------------------------------------------ */
  $(document).on('click', '.postnet-retry-waybill', function(e) {
    e.preventDefault();
    var $button = $(this);
    var $spinner = $button.siblings('.postnet-retry-spinner');
    var $message = $button.siblings('.postnet-retry-message');

    $button.prop('disabled', true);
    $spinner.css('visibility', 'visible');
    $message.hide().removeClass('notice-success notice-error');

    post({ action: 'wc_postnet_retry_waybill', order_id: $button.data('order-id') })
      .done(function(response) {
        $spinner.css('visibility', 'hidden');
        if (response.success) {
          notice($message, 'success', response.data.message);
          setTimeout(function() { location.reload(); }, 2000);
        } else {
          notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + response.data.message);
          $button.prop('disabled', false);
        }
      })
      .fail(function() {
        $spinner.css('visibility', 'hidden');
        notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + params.ajax_error);
        $button.prop('disabled', false);
      });
  });

  /* ---------------------------------------------------------------------
   * Returns & Replacements panel
   * ------------------------------------------------------------------ */
  var $panel = $('#postnet-shipments');
  if (!$panel.length) {
    return;
  }
  var orderId = $panel.data('order-id');
  var $message = $panel.find('.postnet-rl-message');
  var $spinner = $panel.find('.postnet-rl-spinner');

  function busy(on) {
    $spinner.css('visibility', on ? 'visible' : 'hidden');
    $panel.find('.postnet-rl-submit, .postnet-rl-toggle, .postnet-rebook-submit, .postnet-email-link').prop('disabled', on);
  }

  // Serialise a form div's pn_ fields into a plain object jQuery can post.
  function formData($form) {
    var data = {};
    $.each($form.find(':input[name]').serializeArray(), function(_, field) {
      data[field.name] = field.value;
    });
    return data;
  }

  function applyReasonDefault($form) {
    var payer = $form.find('.postnet-reason option:selected').data('payer') || 'customer';
    $form.find('.postnet-payer[value="' + payer + '"]').prop('checked', true).trigger('change');
  }

  function syncCostField($form) {
    var customerPays = $form.find('.postnet-payer:checked').val() === 'customer';
    $form.find('.postnet-cost').prop('disabled', !customerPays);
    $form.find('.postnet-cost-description').text(customerPays
      ? $form.find('.postnet-cost').data('quote-text') || ''
      : '');
  }

  // Show one form at a time.
  $panel.on('click', '.postnet-rl-toggle', function() {
    var $target = $('#' + $(this).data('target'));
    var open = $target.is(':visible');
    $panel.find('.postnet-rl-form').hide();
    $message.hide();
    if (!open) {
      $target.show();
      if (!$target.data('initialised')) {
        $target.data('initialised', true);
        applyReasonDefault($target);
        if ($target.attr('id') === 'postnet-replacement-form') {
          quoteReplacement($target);
        }
      }
    }
  });
  $panel.on('click', '.postnet-rl-cancel', function() {
    $(this).closest('.postnet-rl-form').hide();
  });

  // Reason drives the default payer; payer enables the cost field.
  $panel.on('change', '.postnet-reason', function() {
    applyReasonDefault($(this).closest('.postnet-rl-form'));
  });
  $panel.on('change', '.postnet-payer', function() {
    syncCostField($(this).closest('.postnet-rl-form'));
  });

  // Unticking an item zeroes its quantity; typing a quantity ticks it.
  $panel.on('change', '.postnet-item-include', function() {
    var $qty = $(this).closest('tr').find('.postnet-item-qty');
    if (!this.checked) {
      $qty.data('previous', $qty.val()).val(0);
    } else if (parseInt($qty.val(), 10) === 0) {
      $qty.val($qty.data('previous') || $qty.attr('max'));
    }
    $(this).closest('.postnet-rl-form').trigger('postnet:items');
  });
  $panel.on('change', '.postnet-item-qty', function() {
    var qty = parseInt($(this).val(), 10) || 0;
    $(this).closest('tr').find('.postnet-item-include').prop('checked', qty > 0);
    $(this).closest('.postnet-rl-form').trigger('postnet:items');
  });

  // Return form: door delivery speed only matters for a door destination.
  $panel.on('change', '.postnet-destination', function() {
    var $form = $(this).closest('.postnet-rl-form');
    $form.find('.postnet-service-level-field').toggle($(this).val() !== 'store');
  });

  // Replacement form: quote the delivery cost from the rate settings.
  var quoteTimer = null;
  function quoteReplacement($form) {
    var $cost = $form.find('.postnet-cost');
    var $status = $form.find('.postnet-quote-status');
    if ($cost.data('edited')) {
      return;
    }
    clearTimeout(quoteTimer);
    quoteTimer = setTimeout(function() {
      $status.text(i18n.quoting || '');
      post($.extend({ action: 'wc_postnet_quote_replacement', order_id: orderId }, formData($form)))
        .done(function(response) {
          if (response.success) {
            $cost.val(response.data.cost);
            $cost.data('quote-text', response.data.formatted ? (response.data.formatted + ' from your rate settings; adjust if needed.') : '');
            syncCostField($form);
          }
          $status.text('');
        })
        .fail(function() { $status.text(''); });
    }, 300);
  }
  $panel.on('postnet:items change', '#postnet-replacement-form .postnet-service', function() {
    quoteReplacement($('#postnet-replacement-form'));
  });
  $panel.on('postnet:items', '#postnet-replacement-form', function() {
    quoteReplacement($(this));
  });
  $panel.on('input', '#postnet-replacement-form .postnet-cost', function() {
    $(this).data('edited', true);
  });

  // Submit either form.
  $panel.on('click', '.postnet-rl-submit', function() {
    var $form = $(this).closest('.postnet-rl-form');
    var action = $form.data('action');
    var confirmText = action === 'wc_postnet_book_return' ? i18n.confirm_return : i18n.confirm_replacement;
    if (confirmText && !window.confirm(confirmText)) {
      return;
    }
    $message.hide();
    busy(true);
    post($.extend({ action: action, order_id: orderId }, formData($form)))
      .done(function(response) {
        if (response.success) {
          notice($message, 'success', response.data.message + (response.data.reload ? ' ' + (i18n.reloading || '') : ''));
          if (response.data.reload) {
            setTimeout(function() { location.reload(); }, 1500);
          } else {
            busy(false);
          }
        } else {
          notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + response.data.message);
          busy(false);
        }
      })
      .fail(function() {
        notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + params.ajax_error);
        busy(false);
      });
  });

  // Rebook a collection from a table row.
  $panel.on('click', '.postnet-rebook-toggle', function() {
    $(this).siblings('.postnet-inline-form').toggle();
  });
  $panel.on('click', '.postnet-rebook-submit', function() {
    var $row = $(this).closest('tr');
    var $inline = $(this).closest('.postnet-inline-form');
    if (i18n.confirm_rebook && !window.confirm(i18n.confirm_rebook)) {
      return;
    }
    $message.hide();
    busy(true);
    post({
      action: 'wc_postnet_rebook_collection',
      order_id: orderId,
      shipment_id: $row.data('shipment-id'),
      pickup_date: $inline.find('.postnet-rebook-date').val(),
      ready_time: $inline.find('.postnet-rebook-time').val()
    })
      .done(function(response) {
        if (response.success) {
          notice($message, 'success', response.data.message + ' ' + (i18n.reloading || ''));
          setTimeout(function() { location.reload(); }, 1500);
        } else {
          notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + response.data.message);
          busy(false);
        }
      })
      .fail(function() {
        notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + params.ajax_error);
        busy(false);
      });
  });

  // Payment link: copy and email.
  $panel.on('click', '.postnet-copy-link', function() {
    var $button = $(this);
    var $input = $button.closest('td').find('.postnet-pay-link');
    var value = $input.val();
    var done = function() {
      var original = $button.text();
      $button.text(i18n.copied || 'Copied');
      setTimeout(function() { $button.text(original); }, 1500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(done, function() {
        $input.trigger('select');
        window.alert(i18n.copy_failed || '');
      });
    } else {
      $input.trigger('select');
      try { document.execCommand('copy'); done(); } catch (err) { window.alert(i18n.copy_failed || ''); }
    }
  });
  $panel.on('click', '.postnet-email-link', function() {
    var $row = $(this).closest('tr');
    $message.hide();
    busy(true);
    post({ action: 'wc_postnet_email_payment_link', order_id: orderId, shipment_id: $row.data('shipment-id') })
      .done(function(response) {
        notice($message, response.success ? 'success' : 'error', response.success ? response.data.message : '<strong>' + params.error_label + '</strong> ' + response.data.message);
        busy(false);
      })
      .fail(function() {
        notice($message, 'error', '<strong>' + params.error_label + '</strong> ' + params.ajax_error);
        busy(false);
      });
  });
});
