/* global jeedom, isset, init, handleAjaxError, jeeremiVisuals */

$("#table_cmd").sortable({
  axis: "y",
  cursor: "move",
  items: ".cmd",
  placeholder: "ui-state-highlight",
  tolerance: "intersect",
  forcePlaceholderSize: true
});

function updateRemiPreview(rgb, face) {
  var svg = document.getElementById('svg_remiPreview');
  if (!svg) return;

  if (rgb) {
    var clean = String(rgb).replace(/[^0-9,]/g, '');
    if (clean.split(',').length === 3) {
      var dome = svg.querySelector('.jeeremi-preview-dome');
      if (dome) dome.setAttribute('fill', 'rgb(' + clean + ')');
    }
  }

  var known = ['awakeFace', 'sleepyFace', 'semiAwakeFace', 'blankFace', 'smilyFace'];
  var activeFace = known.indexOf(face) !== -1 ? face : 'smilyFace';
  svg.querySelectorAll('.jeeremi-preview-face').forEach(function (g) {
    g.style.display = (g.getAttribute('data-face') === activeFace) ? '' : 'none';
  });
}

function addCmdToTable(_cmd) {
  if (!isset(_cmd)) {
    var _cmd = { configuration: {} };
  }
  if (!isset(_cmd.configuration)) {
    _cmd.configuration = {};
  }

  var tr = '<tr class="cmd" data-cmd_id="' + init(_cmd.id) + '">';

  tr += '<td class="hidden-xs"><span class="cmdAttr" data-l1key="id"></span></td>';

  tr += '<td>';
  tr += '<div class="input-group">';
  tr += '<input class="cmdAttr form-control input-sm roundedLeft" data-l1key="name" placeholder="{{Nom de la commande}}">';
  tr += '<span class="input-group-btn"><a class="cmdAction btn btn-sm btn-default" data-l1key="chooseIcon" title="{{Choisir une icône}}"><i class="fas fa-icons"></i></a></span>';
  tr += '<span class="cmdAttr input-group-addon roundedRight" data-l1key="display" data-l2key="icon" style="font-size:19px;padding:0 5px 0 0!important;"></span>';
  tr += '</div>';
  tr += '<select class="cmdAttr form-control input-sm" data-l1key="value" style="display:none;margin-top:5px;" title="{{Commande info liée}}">';
  tr += '<option value="">{{Aucune}}</option>';
  tr += '</select>';
  tr += '</td>';

  tr += '<td>';
  tr += '<span class="type" type="' + init(_cmd.type) + '">' + jeedom.cmd.availableType() + '</span>';
  tr += '<span class="subType" subType="' + init(_cmd.subType) + '"></span>';
  tr += '</td>';

  tr += '<td><input class="cmdAttr form-control input-sm" data-l1key="logicalId" readonly></td>';

  tr += '<td>';
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked/>{{Afficher}}</label> ';
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized"/>{{Historiser}}</label> ';
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="display" data-l2key="invertBinary"/>{{Inverser}}</label>';
  tr += '<div style="margin-top:6px;">';
  tr += '<input class="tooltips cmdAttr form-control input-sm" data-l1key="configuration" data-l2key="minValue" placeholder="{{Min}}" title="{{Min}}" style="width:30%;max-width:75px;display:inline-block;margin-right:2px;">';
  tr += '<input class="tooltips cmdAttr form-control input-sm" data-l1key="configuration" data-l2key="maxValue" placeholder="{{Max}}" title="{{Max}}" style="width:30%;max-width:75px;display:inline-block;margin-right:2px;">';
  tr += '<input class="tooltips cmdAttr form-control input-sm" data-l1key="unite" placeholder="{{Unité}}" title="{{Unité}}" style="width:30%;max-width:75px;display:inline-block;">';
  tr += '</div>';
  tr += '</td>';

  tr += '<td><span class="cmdAttr" data-l1key="htmlstate"></span></td>';

  tr += '<td>';
  if (is_numeric(_cmd.id)) {
    tr += '<a class="btn btn-default btn-xs cmdAction" data-action="configure" title="{{Configuration avancée}}"><i class="fas fa-cogs"></i></a> ';
    tr += '<a class="btn btn-default btn-xs cmdAction" data-action="test"><i class="fas fa-rss"></i> {{Tester}}</a> ';
  }
  tr += '<i class="fas fa-minus-circle pull-right cmdAction cursor" data-action="remove" title="{{Supprimer la commande}}"></i>';
  tr += '</td>';

  tr += '</tr>';

  $('#table_cmd tbody').append(tr);
  var $tr = $('#table_cmd tbody tr').last();

  jeedom.eqLogic.buildSelectCmd({
    id: $('.eqLogicAttr[data-l1key=id]').value(),
    filter: { type: 'info' },
    error: function (error) {
      $('#div_alert').showAlert({ message: error.message, level: 'danger' });
    },
    success: function (result) {
      $tr.find('.cmdAttr[data-l1key=value]').append(result);
      $tr.setValues(_cmd, '.cmdAttr');
      jeedom.cmd.changeType($tr, init(_cmd.subType));
    }
  });
}

function printEqLogic(_eqLogic) {
  if (_eqLogic && _eqLogic.id && typeof jeeremiVisuals !== 'undefined' && jeeremiVisuals[_eqLogic.id]) {
    var vis = jeeremiVisuals[_eqLogic.id];
    updateRemiPreview(vis.rgb, vis.face);
  } else {
    updateRemiPreview('62,177,200', 'awakeFace');
  }

  if (!_eqLogic.configuration || typeof _eqLogic.configuration.usePluginWidget === 'undefined' || _eqLogic.configuration.usePluginWidget === '') {
    $('.eqLogicAttr[data-l1key=configuration][data-l2key=usePluginWidget]').prop('checked', true);
  }
}

// Bouton Synchroniser
$('.eqLogicAction[data-action=syncRemi]').off('click').on('click', function () {
  $('#div_alert').showAlert({ message: '{{Synchronisation des REMI en cours...}}', level: 'info' });
  $.ajax({
    type: 'POST',
    url: 'plugins/JeeRemi/core/ajax/JeeRemi.ajax.php',
    data: { action: 'syncRemi' },
    dataType: 'json',
    error: function (request, status, error) {
      handleAjaxError(request, status, error);
    },
    success: function (data) {
      if (data.state != 'ok') {
        $('#div_alert').showAlert({ message: data.result, level: 'danger' });
        return;
      }
      $('#div_alert').showAlert({ message: '{{Synchronisation terminée avec succès. Rechargement...}}', level: 'success' });
      window.location.reload();
    }
  });
});

// Bouton Rafraîchir
$('.eqLogicAction[data-action=refreshRemi]').off('click').on('click', function () {
  var eqId = $('.eqLogicAttr[data-l1key=id]').value();
  if (!eqId) return;
  $('#div_alert').showAlert({ message: '{{Rafraîchissement du REMI en cours...}}', level: 'info' });
  $.ajax({
    type: 'POST',
    url: 'plugins/JeeRemi/core/ajax/JeeRemi.ajax.php',
    data: { action: 'refreshRemi', id: eqId },
    dataType: 'json',
    error: function (request, status, error) {
      handleAjaxError(request, status, error);
    },
    success: function (data) {
      if (data.state != 'ok') {
        $('#div_alert').showAlert({ message: data.result, level: 'danger' });
        return;
      }
      if (data.result && data.result.visual) {
        if (typeof jeeremiVisuals !== 'undefined') {
          jeeremiVisuals[eqId] = data.result.visual;
        }
        updateRemiPreview(data.result.visual.rgb, data.result.visual.face);
      }
      $('#div_alert').showAlert({ message: '{{Données REMI rafraîchies.}}', level: 'success' });
      window.modifyWithoutSave = false;
      $('.eqLogicDisplayCard[data-eqLogic_id=' + eqId + ']').click();
    }
  });
});

// Bouton Dump API
$('.eqLogicAction[data-action=dumpRemi]').off('click').on('click', function () {
  var eqId = $('.eqLogicAttr[data-l1key=id]').value();
  if (!eqId) return;
  $.ajax({
    type: 'POST',
    url: 'plugins/JeeRemi/core/ajax/JeeRemi.ajax.php',
    data: { action: 'dumpRemi', id: eqId },
    dataType: 'json',
    error: function (request, status, error) {
      handleAjaxError(request, status, error);
    },
    success: function (data) {
      if (data.state != 'ok') {
        $('#div_alert').showAlert({ message: data.result, level: 'danger' });
        return;
      }
      $('#div_alert').showAlert({ message: '{{Dump API écrit dans Analyse → Logs → JeeRemi.}}', level: 'success' });
    }
  });
});
