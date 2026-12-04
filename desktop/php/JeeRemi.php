<?php
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
require_once dirname(__FILE__) . '/../../core/class/JeeRemi.class.php';

$plugin = plugin::byId('JeeRemi');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = JeeRemi::byType($plugin->getId());

$remiVisuals = [];
foreach ($eqLogics as $eqLogic) {
    if (method_exists($eqLogic, 'getVisualState')) {
        $remiVisuals[$eqLogic->getId()] = $eqLogic->getVisualState();
    } else {
        $rgb = '';
        $rgbCmd = $eqLogic->getCmd('info', 'background_color_rgb');
        if (is_object($rgbCmd)) {
            $raw = preg_replace('/[^0-9,]/', '', (string) $rgbCmd->execCmd());
            if (count(explode(',', $raw)) === 3) {
                $rgb = $raw;
            }
        }
        if ($rgb === '') {
            $colorCmd = $eqLogic->getCmd('info', 'background_color');
            $colorName = is_object($colorCmd) ? trim((string) $colorCmd->execCmd()) : 'blue';
            $arr = JeeRemi::COLOR_MAP[$colorName] ?? JeeRemi::COLOR_MAP['blue'];
            $rgb = implode(',', $arr);
        }
        $faceCmd = $eqLogic->getCmd('info', 'face');
        $face = is_object($faceCmd) ? trim((string) $faceCmd->execCmd()) : 'awakeFace';
        $remiVisuals[$eqLogic->getId()] = ['rgb' => $rgb, 'face' => ($face !== '' ? $face : 'awakeFace')];
    }
}
sendVarToJS('jeeremiVisuals', $remiVisuals);
?>

<div class="row row-overflow">
  <!-- Liste des équipements -->
  <div class="col-xs-12 eqLogicThumbnailDisplay">
    <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
    <div class="eqLogicThumbnailContainer">
      <div class="cursor eqLogicAction logoPrimary" data-action="syncRemi">
        <i class="fas fa-sync"></i>
        <br/>
        <span>{{Synchroniser}}</span>
      </div>
      <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
        <i class="fas fa-wrench"></i>
        <br/>
        <span>{{Configuration}}</span>
      </div>
    </div>

    <legend><i class="fas fa-clock"></i> {{Mes REMI}}</legend>
    <?php if (count($eqLogics) === 0) { ?>
      <br/>
      <div class="text-center" style="font-size:1.2em;font-weight:bold;">
        {{Aucun réveil REMI trouvé. Configurez votre compte UrbanHello puis cliquez sur "Synchroniser".}}
      </div>
    <?php } else { ?>
      <div class="input-group" style="margin:5px;">
        <input class="form-control roundedLeft" placeholder="{{Rechercher}}" id="in_searchEqlogic"/>
        <div class="input-group-btn">
          <a id="bt_resetSearch" class="btn" style="width:30px"><i class="fas fa-times"></i></a>
          <a class="btn roundedRight hidden" id="bt_pluginDisplayAsTable" data-coreSupport="1" data-state="0"><i class="fas fa-grip-lines"></i></a>
        </div>
      </div>

      <div class="eqLogicThumbnailContainer">
        <?php
        foreach ($eqLogics as $eqLogic) {
            $opacity = ($eqLogic->getIsEnable()) ? '' : 'disableCard';
            $vis = $remiVisuals[$eqLogic->getId()];
            $imgDataUri = JeeRemi::renderRemiDataUri($vis['rgb'], $vis['face']);

            echo '<div class="eqLogicDisplayCard cursor ' . $opacity . '" data-eqLogic_id="' . $eqLogic->getId() . '">';
            echo '<img src="' . $imgDataUri . '" style="object-fit:contain;"/>';
            echo '<br/>';
            echo '<span class="name">' . $eqLogic->getHumanName(true, true) . '</span>';
            echo '</div>';
        }
        ?>
      </div>
    <?php } ?>
  </div>

  <!-- Panneau de configuration d'un équipement -->
  <div class="col-xs-12 eqLogic" style="display:none;">
    <div class="input-group pull-right" style="display:inline-flex;">
      <span class="input-group-btn">
        <a class="btn btn-sm btn-info eqLogicAction roundedLeft" data-action="refreshRemi" title="{{Rafraîchir depuis UrbanHello}}">
          <i class="fas fa-sync"></i> {{Rafraîchir}}
        </a>
        <a class="btn btn-sm btn-default eqLogicAction" data-action="dumpRemi" title="{{Écrire le JSON brut de l'API dans Analyse → Logs → JeeRemi}}">
          <i class="fas fa-bug"></i> {{Dump API}}
        </a>
        <a class="btn btn-sm btn-default eqLogicAction" data-action="configure">
          <i class="fas fa-cogs"></i><span class="hidden-xs"> {{Configuration avancée}}</span>
        </a>
        <a class="btn btn-sm btn-success eqLogicAction" data-action="save">
          <i class="fas fa-check-circle"></i> {{Sauvegarder}}
        </a>
        <a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove">
          <i class="fas fa-minus-circle"></i> {{Supprimer}}
        </a>
      </span>
    </div>

    <ul class="nav nav-tabs" role="tablist">
      <li role="presentation">
        <a href="#" class="eqLogicAction" aria-controls="home" role="tab" data-toggle="tab" data-action="returnToThumbnailDisplay">
          <i class="fas fa-arrow-circle-left"></i>
        </a>
      </li>
      <li role="presentation" class="active">
        <a href="#eqlogictab" aria-controls="home" role="tab" data-toggle="tab">
          <i class="fas fa-tachometer-alt"></i> {{Équipement}}
        </a>
      </li>
      <li role="presentation">
        <a href="#commandtab" aria-controls="profile" role="tab" data-toggle="tab">
          <i class="fas fa-list"></i> {{Commandes}}
        </a>
      </li>
    </ul>

    <div class="tab-content">
      <!-- Onglet Équipement -->
      <div role="tabpanel" class="tab-pane active" id="eqlogictab">
        <form class="form-horizontal">
          <fieldset>
            <div class="col-lg-6">
              <legend><i class="fas fa-wrench"></i> {{Paramètres généraux}}</legend>

              <div class="form-group">
                <label class="col-sm-4 control-label">{{Nom de l'équipement}}</label>
                <div class="col-sm-6">
                  <input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display:none;"/>
                  <input type="text" class="eqLogicAttr form-control" data-l1key="name" placeholder="{{Nom du REMI}}"/>
                </div>
              </div>

              <div class="form-group">
                <label class="col-sm-4 control-label">{{Objet parent}}</label>
                <div class="col-sm-6">
                  <select id="sel_object" class="eqLogicAttr form-control" data-l1key="object_id">
                    <option value="">{{Aucun}}</option>
                    <?php
                    $options = '';
                    foreach ((jeeObject::buildTree(null, false)) as $object) {
                        $options .= '<option value="' . $object->getId() . '">' . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber')) . $object->getName() . '</option>';
                    }
                    echo $options;
                    ?>
                  </select>
                </div>
              </div>

              <div class="form-group">
                <label class="col-sm-4 control-label">{{Catégorie}}</label>
                <div class="col-sm-8">
                  <?php
                  foreach (jeedom::getConfiguration('eqLogic:category') as $key => $value) {
                      echo '<label class="checkbox-inline">';
                      echo '<input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="' . $key . '" />' . $value['name'];
                      echo '</label>';
                  }
                  ?>
                </div>
              </div>

              <div class="form-group">
                <label class="col-sm-4 control-label">{{Options}}</label>
                <div class="col-sm-6">
                  <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" checked/>{{Activer}}</label>
                  <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" checked/>{{Visible}}</label>
                </div>
              </div>

              <div class="form-group">
                <label class="col-sm-4 control-label">{{Widget graphique REMI}}</label>
                <div class="col-sm-6">
                  <label class="checkbox-inline">
                    <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="usePluginWidget" checked/>
                    {{Activer le widget dédié sur le Dashboard}}
                  </label>
                </div>
              </div>
            </div>

            <div class="col-lg-6">
              <legend><i class="fas fa-info-circle"></i> {{Informations REMI}}</legend>

              <div class="form-group">
                <label class="col-sm-4 control-label">{{Identifiant UrbanHello}}</label>
                <div class="col-sm-6">
                  <span class="eqLogicAttr label label-info" data-l1key="logicalId" style="font-size:1em;"></span>
                </div>
              </div>

              <div class="form-group">
                <div class="col-sm-12 text-center" style="margin-top:20px;">
                  <?php echo JeeRemi::renderRemiSvg('62,177,200', 'awakeFace', '155px', 'svg_remiPreview'); ?>
                </div>
              </div>
            </div>
          </fieldset>
        </form>
      </div>

      <!-- Onglet Commandes -->
      <div role="tabpanel" class="tab-pane" id="commandtab">
        <div class="table-responsive" style="margin-top:10px;">
          <table id="table_cmd" class="table table-bordered table-condensed">
            <thead>
              <tr>
                <th class="hidden-xs" style="width:55px;">ID</th>
                <th style="min-width:220px;">{{Nom}}</th>
                <th style="width:130px;">{{Type}}</th>
                <th style="min-width:150px;">{{Logical ID}}</th>
                <th style="min-width:190px;">{{Options}}</th>
                <th style="min-width:120px;">{{Valeur}}</th>
                <th style="width:130px;">{{Actions}}</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include_file('desktop', 'JeeRemi', 'js', 'JeeRemi'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
