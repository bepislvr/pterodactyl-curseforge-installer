@if (!empty($keyRemoved))
  <div class="alert alert-success">
    <strong>API key removed.</strong> Search and installs are disabled until a new key is saved.
  </div>
@endif
@if (!empty($keyUnreadable) && empty($idCheck))
  <div class="alert alert-warning">
    <strong>The saved API key cannot be decrypted.</strong> This happens when the panel's APP_KEY has changed.
    Search and installs are disabled until you enter the key again (or remove it below).
  </div>
@endif
@if (isset($idCheck) && is_array($idCheck))
  <div class="alert {{ $idCheck['ok'] ? 'alert-success' : 'alert-warning' }}">
    <strong>API key saved.</strong>
    @if ($idCheck['ok'])
      CurseForge confirmed the game and class IDs this extension uses: {{ $idCheck['message'] }}
    @else
      Warning: could not confirm the game and class IDs this extension uses
      (Minecraft = {{ $gameId }}, Modpacks = {{ $classId }}). {{ $idCheck['message'] }}
    @endif
  </div>
@endif
<form action="{{ $root }}" method="POST">
  <div class="box box-primary">
    <div class="box-header with-border">
      <h3 class="box-title">Modpack Installer</h3>
    </div>
    <div class="box-body">
      <div class="form-group">
        <label for="api_key" class="control-label">CurseForge API key</label>
        <input
          type="password"
          id="api_key"
          name="api_key"
          class="form-control"
          placeholder="{{ $hasKey ? 'A key is saved. Leave blank to keep it.' : 'Paste your API key' }}"
          autocomplete="off"
        />
        <p class="text-muted small">
          Apply for your own key with CurseForge (see the README, "Terms and compliance"). A key is personal:
          do not share it or reuse someone else's. It is stored in the panel database, encrypted with the panel's
          APP_KEY, only used server-side and never shown again.
        </p>
        <p class="text-muted small">
          <strong>Before uninstalling this extension, remove the saved key here.</strong> Uninstalling does not delete
          it from the panel database, and the CurseForge API terms require deleting all copies of the key when you
          stop using the API.
        </p>
      </div>
      @if ($hasKey)
        <div class="checkbox">
          <label>
            <input type="checkbox" name="remove_key" value="1" /> Remove the saved key
          </label>
        </div>
      @endif
      <p class="text-muted small">
        This extension is not affiliated with or endorsed by CurseForge or Overwolf.
        NOT AN OFFICIAL MINECRAFT PRODUCT. NOT APPROVED BY OR ASSOCIATED WITH MOJANG OR MICROSOFT.
      </p>
    </div>
    <div class="box-footer">
      {!! csrf_field() !!}
      {!! method_field('PATCH') !!}
      <button type="submit" class="btn btn-primary pull-right">Save</button>
    </div>
  </div>
</form>

<div class="box box-default">
  <div class="box-header with-border">
    <h3 class="box-title">Modpack server egg</h3>
  </div>
  @if (isset($eggResult) && is_array($eggResult))
    <div class="box-body">
      <div class="alert {{ $eggResult['ok'] ? 'alert-success' : 'alert-warning' }}" style="margin-bottom: 0">{{ $eggResult['message'] }}</div>
    </div>
  @endif
  <form action="{{ $root }}" method="POST">
    <div class="box-body">
      <p>
        @if ($egg)
          The egg "{{ $eggName }}" is imported (egg ID {{ $egg['id'] }}). Pressing the button again updates it from the
          copy shipped with this extension; it never makes a second copy.
        @else
          Server creation needs the egg "{{ $eggName }}". It is not imported yet. It goes into the Minecraft nest.
        @endif
      </p>
      <p class="text-muted small">
        The egg's install script does nothing; its startup command runs the server pack's start script (variable
        START_SCRIPT). Images: ghcr.io/pterodactyl/yolks Java 8, 11, 16, 17, 21 and 25.
        <strong>Uninstalling this extension does not remove the egg</strong>, so servers using it keep working; delete
        it under Admin &gt; Nests &gt; Minecraft if you no longer need it (only when no server uses it).
      </p>
    </div>
    <div class="box-footer">
      {!! csrf_field() !!}
      <input type="hidden" name="action" value="import_egg" />
      <button type="submit" class="btn btn-default pull-right">{{ $egg ? 'Update egg' : 'Import egg' }}</button>
    </div>
  </form>
</div>

<div class="box box-default" id="mpi-create">
  <div class="box-header with-border">
    <h3 class="box-title">Create a server from a modpack</h3>
  </div>
  <div class="box-body">
    @if (!$egg)
      <p class="text-warning">Import the egg above first.</p>
    @else
      <p class="text-muted small">
        Administrators only. Creates a new server with the egg above, installs the pack's official server pack into
        it, and sets the start script when exactly one is found. The server is <strong>never started</strong>, and the
        Minecraft EULA is never accepted: that stays the server owner's own action. If the pack install fails, the
        server is kept and you can delete it here. Each creation makes about 5 CurseForge requests plus the search.
      </p>
      <div id="mpi-search-block">
      <div class="row">
        <div class="col-md-8 form-group">
          <label for="mpi-q" class="control-label">Modpack</label>
          <input id="mpi-q" class="form-control" maxlength="100" placeholder="Name, CurseForge URL, slug or project ID" />
        </div>
        <div class="col-md-4 form-group">
          <label class="control-label">&nbsp;</label>
          <div>
            <button type="button" class="btn btn-default" id="mpi-search">Search</button>
            <button type="button" class="btn btn-default" id="mpi-lookup">Look up URL/ID</button>
          </div>
        </div>
      </div>
      <div id="mpi-results"></div>
      </div>
      <div id="mpi-form" style="display: none">
        <div class="well well-sm" id="mpi-selected" aria-label="Selected pack">
          <p class="text-muted small" style="margin: 0">Selected pack</p>
          <h4 style="margin: 4px 0" id="mpi-sel-name"></h4>
          <p style="margin: 0">
            <span id="mpi-sel-authors"></span><br />
            Minecraft: <strong id="mpi-sel-mc"></strong> &middot; Loader: <strong id="mpi-sel-loader"></strong>
            <span id="mpi-sel-link"></span>
          </p>
          <button type="button" class="btn btn-default btn-sm" id="mpi-change" style="margin-top: 6px">Change pack</button>
        </div>
        <div class="row">
          <div class="col-md-6 form-group">
            <label for="mpi-version" class="control-label">Server pack version</label>
            <select id="mpi-version" class="form-control"></select>
          </div>
          <div class="col-md-6 form-group">
            <label for="mpi-image" class="control-label">Java image</label>
            <select id="mpi-image" class="form-control"></select>
            <p class="text-muted small" id="mpi-image-hint"></p>
          </div>
        </div>
        <div class="row">
          <div class="col-md-6 form-group">
            <label for="mpi-name" class="control-label">Server name</label>
            <input id="mpi-name" class="form-control" maxlength="191" autocomplete="off" />
            <p class="text-muted small">Type a name; it is not taken from the pack.</p>
          </div>
          <div class="col-md-6 form-group">
            <label for="mpi-owner" class="control-label">Owner (username or e-mail)</label>
            <input id="mpi-owner" class="form-control" maxlength="191" autocomplete="off" />
          </div>
        </div>
        <div class="row">
          <div class="col-md-6 form-group">
            <label for="mpi-node" class="control-label">Node</label>
            <select id="mpi-node" class="form-control"></select>
          </div>
          <div class="col-md-6 form-group">
            <label for="mpi-alloc" class="control-label">Allocation (free ones on this node)</label>
            <select id="mpi-alloc" class="form-control"></select>
          </div>
        </div>
        <div class="row">
          <div class="col-md-4 form-group">
            <label for="mpi-memory" class="control-label">Memory (MiB)</label>
            <input id="mpi-memory" type="number" min="128" class="form-control" value="6144" />
          </div>
          <div class="col-md-4 form-group">
            <label for="mpi-disk" class="control-label">Disk (MiB)</label>
            <input id="mpi-disk" type="number" min="1024" class="form-control" value="20480" />
          </div>
          <div class="col-md-4 form-group">
            <label for="mpi-cpu" class="control-label">CPU limit (%, 0 = no limit)</label>
            <input id="mpi-cpu" type="number" min="0" class="form-control" value="0" />
          </div>
        </div>
        <div class="checkbox" id="mpi-bootstrap-box" style="display: none">
          <label>
            <input type="checkbox" id="mpi-bootstrap" />
            I understand that this pack is only a starter: it downloads the real server files from other websites
            when the server first starts, outside this extension's control.
          </label>
        </div>
        <button type="button" class="btn btn-primary" id="mpi-create-btn">Create server</button>
      </div>
      <div id="mpi-status" role="status" aria-live="polite" style="margin-top: 10px"></div>
      <div id="mpi-delete" style="display: none; margin-top: 10px">
        <label for="mpi-delete-name" class="control-label">Type the server's name to delete it</label>
        <div class="input-group">
          <input id="mpi-delete-name" class="form-control" autocomplete="off" />
          <span class="input-group-btn"><button type="button" class="btn btn-danger" id="mpi-delete-btn">Delete this server</button></span>
        </div>
      </div>
    @endif
  </div>
</div>

@if ($egg)
<script>
(function () {
  // All values are inserted with textContent: names from CurseForge are never parsed as HTML.
  var base = '/extensions/modpackinstaller/admin';
  var token = @json(csrf_token());
  var $ = function (id) { return document.getElementById(id); };
  var state = { pack: null, versions: [], nodes: [], run: null, note: null, timer: null, busy: false };

  function call(method, path, body) {
    return fetch(base + path, {
      method: method,
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
      body: body ? JSON.stringify(body) : undefined,
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) {
          var msg = data.error || (data.errors && data.errors[0] && data.errors[0].detail) || data.message || ('Request failed (HTTP ' + res.status + ').');
          var err = new Error(msg); err.data = data; throw err;
        }
        return data;
      });
    });
  }
  function el(tag, text, cls) { var e = document.createElement(tag); if (text !== undefined) e.textContent = text; if (cls) e.className = cls; return e; }
  function option(value, text) { var o = el('option', text); o.value = value; return o; }
  function show(id, on) { $(id).style.display = on ? '' : 'none'; }
  function status(text, cls) {
    var s = $('mpi-status'); s.textContent = '';
    if (text) s.appendChild(el('p', text, cls || ''));
    // Shown for the whole run when the pack's contents could not be checked before the server was created.
    if (state.run && state.note) s.appendChild(el('p', state.note, 'text-warning'));
    return s;
  }

  function loadOptions() {
    return call('GET', '/options').then(function (o) {
      state.nodes = o.nodes || [];
      var img = $('mpi-image'); img.textContent = '';
      (o.egg ? o.egg.images : []).forEach(function (i) { img.appendChild(option(i, i)); });
      var node = $('mpi-node'); node.textContent = '';
      state.nodes.forEach(function (n) { node.appendChild(option(n.id, n.name)); });
      fillAllocations();
    });
  }
  function fillAllocations() {
    var id = Number($('mpi-node').value), a = $('mpi-alloc'); a.textContent = '';
    var n = state.nodes.filter(function (x) { return x.id === id; })[0];
    (n ? n.allocations : []).forEach(function (x) { a.appendChild(option(x.id, x.label)); });
    if (!a.options.length) a.appendChild(option('', 'No free allocation on this node'));
  }
  function search() {
    // The search is hidden while a pack is selected; a lookup in progress is not interrupted.
    if (state.busy || state.pack) return;
    var q = $('mpi-q').value.trim(), box = $('mpi-results'); box.textContent = '';
    status('Searching...');
    call('POST', '/search', { query: q }).then(function (r) {
      if (state.pack || state.busy) return; // a pack was picked meanwhile: drop these results
      status('');
      if (!r.results || !r.results.length) { box.appendChild(el('p', 'No modpacks found.', 'text-muted')); return; }
      var list = el('div', undefined, 'list-group');
      r.results.forEach(function (p) {
        var item = el('button', undefined, 'list-group-item'); item.type = 'button';
        item.appendChild(el('strong', p.name));
        if (p.distributionDisabled) {
          // The author does not allow third-party downloads: no request is made for such a pack.
          item.appendChild(el('span', '  manual download only', 'text-warning small'));
          item.addEventListener('click', function () { status('The author of this pack does not allow downloads through other apps. It cannot be installed from here.', 'text-warning'); });
        } else {
          item.appendChild(el('span', p.hasServerPack ? '  server pack' : '', 'text-success small'));
          item.addEventListener('click', function () { lookup(String(p.id)); });
        }
        list.appendChild(item);
      });
      box.appendChild(list);
    }).catch(function (e) { status(e.message, 'text-danger'); });
  }
  // No pack selected: form and card hidden and emptied, search shown. Leaves the search text and the status alone.
  function resetPack() {
    state.pack = null; state.versions = [];
    show('mpi-form', false); show('mpi-bootstrap-box', false); $('mpi-bootstrap').checked = false;
    ['mpi-sel-name', 'mpi-sel-authors', 'mpi-sel-mc', 'mpi-sel-loader', 'mpi-sel-link', 'mpi-version'].forEach(function (id) { $(id).textContent = ''; });
    show('mpi-search-block', true);
  }
  // "Change pack": back to an empty search.
  function changePack() {
    resetPack(); $('mpi-q').value = ''; $('mpi-results').textContent = ''; status(''); $('mpi-q').focus();
  }
  function lookup(query) {
    if (state.busy) return; // one lookup at a time: a second click cannot race into the card
    state.busy = true; resetPack();
    status('Looking up the pack...');
    var found = null;
    call('POST', '/resolve', { query: query }).then(function (r) {
      found = r;
      return loadOptions();
    }).then(function () {
      // After loadOptions(): it rebuilds the image list, which would drop a selection made before it.
      selectPack(found);
    }).catch(function (e) { resetPack(); status(e.message, 'text-danger'); })
      .then(function () { state.busy = false; });
  }
  // Shows the pack as the selected-pack card and hides the search, emptied, so no other search text can be in view
  // or submitted while this pack is selected.
  function selectPack(r) {
    state.pack = r.modpack; state.versions = r.versions;
    $('mpi-sel-name').textContent = r.modpack.name;
    var authors = r.modpack.authors || [];
    $('mpi-sel-authors').textContent = authors.length ? 'by ' + authors.join(', ') : 'Author not listed';
    var link = $('mpi-sel-link'); link.textContent = '';
    if (/^https:\/\/(www\.)?curseforge\.com\//.test(r.modpack.projectUrl || '')) {
      link.appendChild(document.createTextNode(' \u00b7 '));
      var a = el('a', 'CurseForge page'); a.href = r.modpack.projectUrl; a.target = '_blank'; a.rel = 'noopener noreferrer';
      link.appendChild(a);
    }
    var v = $('mpi-version'); v.textContent = '';
    r.versions.forEach(function (x) { v.appendChild(option(x.serverPackFileId, x.displayName + ' (' + x.gameVersions.join(', ') + ')')); });
    $('mpi-q').value = ''; $('mpi-results').textContent = ''; show('mpi-search-block', false);
    versionChanged();
    status('');
    show('mpi-form', true);
  }
  function versionChanged() {
    var id = Number($('mpi-version').value);
    var x = state.versions.filter(function (v) { return v.serverPackFileId === id; })[0];
    var hint = $('mpi-image-hint');
    // The card follows the selected version: Minecraft version and loader can differ between versions.
    $('mpi-sel-mc').textContent = x && x.minecraft ? x.minecraft : 'not found';
    $('mpi-sel-loader').textContent = x && x.loaders && x.loaders.length ? x.loaders.join(', ') : 'not named by the pack';
    show('mpi-bootstrap-box', false); $('mpi-bootstrap').checked = false;
    if (x && x.suggestedImage) {
      $('mpi-image').value = x.suggestedImage;
      hint.textContent = 'Suggested for Minecraft ' + x.minecraft + ': ' + x.suggestedImage + '. You can change it.';
    } else {
      hint.textContent = 'No Minecraft version found for this file: choose the image yourself.';
    }
  }
  function create() {
    // Only the pack on the card can be submitted: never while the search is open or holds text.
    if (!state.pack || state.busy || $('mpi-search-block').style.display !== 'none' || $('mpi-q').value.trim() !== '') {
      status('Select a pack first: search, then pick one from the list.', 'text-danger');
      return;
    }
    var body = {
      mod_id: state.pack.id, server_pack_file_id: Number($('mpi-version').value), name: $('mpi-name').value,
      owner: $('mpi-owner').value, node_id: Number($('mpi-node').value), allocation_id: Number($('mpi-alloc').value),
      memory: Number($('mpi-memory').value), disk: Number($('mpi-disk').value), cpu: Number($('mpi-cpu').value),
      image: $('mpi-image').value, confirm_bootstrap: $('mpi-bootstrap').checked,
    };
    if (!window.confirm('Create the server "' + body.name + '" and install the pack into it? It will not be started.')) return;
    state.run = null; state.note = null; show('mpi-delete', false);
    $('mpi-create-btn').disabled = true; status('Checking the pack and creating the server...');
    call('POST', '/create', body).then(function (r) {
      state.run = r.runId; state.note = r.contentsNote || null; show('mpi-form', false); poll();
    }).catch(function (e) {
      $('mpi-create-btn').disabled = false;
      if (e.data && e.data.needsBootstrapConfirm) show('mpi-bootstrap-box', true);
      status(e.message, 'text-danger');
    });
  }
  var steps = { waiting_for_egg_install: 'Waiting for the panel to install the server', downloading: 'Downloading the server pack',
    verifying: 'Checking the download', extracting: 'Extracting', cleaning_up: 'Cleaning up', configuring: 'Setting the start script' };
  function poll() {
    call('GET', '/runs/' + state.run).then(function (r) {
      if (r.state === 'running') {
        status((steps[r.step] || 'Working') + (r.percent !== null && r.percent !== undefined ? ' (' + r.percent + '%)' : '') +
          '... Server ID ' + r.serverId + ', image ' + r.image + '.');
        state.timer = setTimeout(poll, 2000);
        return;
      }
      // The run has ended (or is unknown): back to an empty search for the next creation. The delete box stays.
      resetPack(); $('mpi-q').value = ''; $('mpi-results').textContent = '';
      if (r.state === 'none') { status('The run is no longer known. Check Admin > Servers.', 'text-warning'); return; }
      var s = status(r.message, r.state === 'done' ? 'text-success' : 'text-danger');
      (r.warnings || []).forEach(function (w) { s.appendChild(el('p', w, 'text-warning')); });
      s.appendChild(el('p', 'Server ID ' + r.serverId + ' (' + r.serverIdentifier + '), image ' + r.image +
        ', start script: ' + (r.startScript || 'not set') + '.', 'text-muted'));
      show('mpi-delete', !!r.deletable);
      $('mpi-create-btn').disabled = false;
    }).catch(function (e) { status(e.message + ' Retrying...', 'text-warning'); state.timer = setTimeout(poll, 4000); });
  }
  function del() {
    if (!window.confirm('Delete this server and its files?')) return;
    $('mpi-delete-btn').disabled = true;
    call('POST', '/runs/' + state.run + '/delete-server', { confirm_name: $('mpi-delete-name').value }).then(function () {
      show('mpi-delete', false); status('The server was deleted.', 'text-success');
    }).catch(function (e) { $('mpi-delete-btn').disabled = false; status(e.message, 'text-danger'); });
  }

  $('mpi-search').addEventListener('click', search);
  $('mpi-q').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); search(); } });
  $('mpi-lookup').addEventListener('click', function () { var q = $('mpi-q').value.trim(); if (q) lookup(q); });
  $('mpi-change').addEventListener('click', changePack);
  $('mpi-version').addEventListener('change', versionChanged);
  $('mpi-node').addEventListener('change', fillAllocations);
  $('mpi-create-btn').addEventListener('click', create);
  $('mpi-delete-btn').addEventListener('click', del);
})();
</script>
@endif
