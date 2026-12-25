/* Shared-service workspace. Text from records/configuration is never inserted as HTML. */
(() => {
  "use strict";
  const config = window.vfWorkspace;
  if (!config) return;
  const $ = (selector) => document.querySelector(selector);
  const el = (tag, attributes = {}, children = []) => {
    const node = document.createElement(tag);
    Object.entries(attributes).forEach(([key, value]) => {
      if (key === "text") node.textContent = value;
      else if (key.startsWith("on")) node.addEventListener(key.slice(2), value);
      else if (key === "checked" || key === "disabled" || key === "selected")
        node[key] = value;
      else node.setAttribute(key, value);
    });
    children
      .flat()
      .filter(Boolean)
      .forEach((child) =>
        node.append(
          child.nodeType ? child : document.createTextNode(String(child)),
        ),
      );
    return node;
  };
  // Icons are decorative CSS glyphs keyed by data-icon, so accessible names stay the visible label.
  const button = (text, action, primary = false, icon) =>
    el("button", {
      type: "button",
      class: `vf-button${primary ? " vf-primary" : ""}`,
      text,
      onclick: action,
      ...(icon ? { "data-icon": icon } : {}),
    });
  const starterTemplates = [
    { slug: "projects", label: "Projects", singular: "Project", fields: {
      stage: { type: "select", label: "Stage", choices: { planned: "Planned", active: "Active", complete: "Complete" } },
      hours: { type: "number", label: "Hours" },
      budget: { type: "number", label: "Budget" },
    } },
    { slug: "contacts", label: "Contacts", singular: "Contact", fields: {
      email: { type: "email", label: "Email" },
      phone: { type: "text", label: "Phone" },
      company: { type: "text", label: "Company" },
    } },
  ];
  const navigationMenu = (label, className, items) => {
    const summary = el("summary", { class: "vf-button", text: label });
    const disclosure = el("details", { class: className + " vf-disclosure", name: "vf-navigation" }, [
      summary, el("div", { class: "vf-navigation-menu" }, items),
    ]);
    items.forEach(item => item.addEventListener("click", () => {
      disclosure.open = false;
      summary.focus();
    }, true));
    return disclosure;
  };
  const state = {
    objects: [],
    object: null,
    query: { page: 1, per_page: 20 },
    rows: [],
    columns: [],
    availableColumns: [],
    stickyHeader: true,
    views: [],
    selected: new Set(),
    layout: "cards",
    generation: 0,
  };
  let refreshGeneration = 0;
  let navigationGeneration = 0;
  let refreshing = false;
  let tableGeneration = 0;
  const abandoned = Symbol("abandoned workspace operation");
  function captureNavigation() {
    const refresh = refreshGeneration, navigation = navigationGeneration, object = state.object;
    return () => !!object && !refreshing && refresh === refreshGeneration && navigation === navigationGeneration && object === state.object;
  }
  function captureTable() {
    const current = captureNavigation(), generation = tableGeneration;
    return () => current() && generation === tableGeneration;
  }
  function beginTable(current = captureNavigation()) {
    if (!current()) return current;
    const generation = ++tableGeneration;
    $("#vf-content").setAttribute("aria-busy", "false");
    return () => current() && generation === tableGeneration;
  }
  function owned(current) {
    const owner = current, independent = dialogSession?.independent;
    const refresh = refreshGeneration, navigation = navigationGeneration, intent = dialogGeneration;
    current = () => owner() && intent === dialogGeneration && (independent || (refresh === refreshGeneration && navigation === navigationGeneration));
    const table = captureTable();
    const check = () => { if (!current()) throw abandoned; };
    check();
    const wait = async (promise, valid = current) => {
      const check = () => { if (!valid()) throw abandoned; };
      try { const value = await promise; check(); return value; }
      catch (error) { check(); throw error; }
    };
    return {
      current, wait,
      openDialog: (...args) => { check(); openDialog(...args); },
      request: (operation, data) => { check(); return wait(request(operation, data)); },
      load: () => wait(load(() => current() && table()), () => current() && table()),
    };
  }
  const navigationAction = (action, current = captureNavigation()) => safe((...args) => {
    if (current()) return action(...args);
  });
  const dialogAction = action => safe(event => {
    const current = fieldOwner(event.currentTarget);
    if (!current() || action.busy) throw abandoned;
    pendingDialog = null; ++dialogGeneration;
    clearNotice();
    return action({ ...owned(current), control: event.currentTarget }, event);
  });
  // A toolbar lookup reserves replacement intent without abandoning the visible draft.
  const dialogIntent = action => navigationAction(async event => {
    if (action.busy) throw abandoned;
    const current = beginDialog();
    try { return await action({ ...owned(current), control: event.currentTarget }); }
    catch (error) { if (current()) pendingDialog = null; throw error; }
  });
  function mutation(write, complete, table = false) {
    let committed = false, result, title, running = false;
    const recover = async function(initial) {
      if (running || !initial.current()) throw abandoned;
      running = true;
      const operation = table ? { ...owned(beginTable(initial.current)), control: initial.control } : initial;
      const control = operation.control, session = dialogSession, submit = $("#vf-dialog-submit");
      // Another action in this dialog would abandon the write before its result appears.
      const held = [...$("#vf-dialog-body").querySelectorAll("button"), submit].filter(node => !node.disabled);
      held.forEach(node => { node.disabled = true; });
      if (!committed) title = control?.textContent;
      try {
        if (!committed) { result = await write(operation); committed = true; }
        if (!operation.current()) throw abandoned;
        if (control) {
          control.textContent = control === submit ? "Retry refresh" : "Retry";
          if (control === submit) {
            $("#vf-dialog-body").querySelector("[data-record-dirty]")?.removeAttribute("data-record-dirty");
            $("#vf-dialog-body").querySelectorAll("input,select,textarea,button").forEach(node => { node.disabled = true; });
          }
        }
        if (await complete(operation, result) === false) throw abandoned;
        committed = false; result = undefined;
        if (control && operation.current()) control.textContent = title;
      } finally {
        running = false;
        // The submit button belongs to its dialog. A saved form stays frozen until its refresh succeeds.
        held.forEach(node => {
          if (node === submit ? session === dialogSession : control !== submit || !committed) node.disabled = false;
        });
      }
    };
    Object.defineProperty(recover, "busy", { get: () => running });
    return recover;
  }
  const clearNotice = () => $("#vf-dialog-body").querySelector(".vf-dialog-notice")?.remove();
  const notify = (message, error = false) => {
    const banner = (modal = false) => el("div", {
      class: `vf-alert${error ? " vf-error" : ""}${modal ? " vf-dialog-notice" : ""}`,
      ...(modal ? { role: error ? "alert" : "status" } : {}),
      text: message,
    });
    $("#vf-feedback").replaceChildren(banner());
    clearNotice();
    // A modal covers the page feedback and hides it from assistive technology.
    if ($("#vf-dialog").open && presentationMode !== "panel") $("#vf-dialog-body").prepend(banner(true));
  };
  const request = async (operation, data = {}) => {
    const body = new URLSearchParams({
      action: "acf_vf_workspace",
      nonce: config.nonce,
      operation,
      data: JSON.stringify(data),
    });
    const response = await fetch(config.url, {
      method: "POST",
      credentials: "same-origin",
      body,
    });
    const result = await response.json();
    if (!result.success) {
      const errors = result.data?.data?.errors || [];
      const seen = new Set();
      const details = errors
        .filter((item) => {
          const key = item.field || item.message;
          if (seen.has(key)) return false;
          seen.add(key);
          return true;
        })
        .map(
          (item) =>
            `${state.object?.fields[item.field]?.label || item.field || "Record"}: ${item.message}`,
        )
        .join("; ");
      throw Object.assign(new Error(
        details ||
          result.data?.message ||
          "The request failed. Please try again.",
      ), { fields: errors });
    }
    return result.data;
  };
  const safe =
    (action) =>
    async (...args) => {
      try {
        await action(...args);
      } catch (error) {
        if (error !== abandoned) notify(error.message, true);
      }
    };
  const label = (name, control, help = "") => {
    const simple = ["INPUT", "SELECT", "TEXTAREA"].includes(control.tagName);
    // A wrapping label would activate the first checkbox or button in a group.
    return el(simple ? "label" : "div", {
      class: "vf-field",
      ...(!simple ? { role: "group", "aria-label": name } : {}),
    }, [
      el("span", { text: name }),
      control,
      help ? el("small", { text: help }) : null,
    ]);
  };
  const input = (value = "", type = "text", attrs = {}) =>
    el("input", { type, value: value ?? "", ...attrs });
  // Integer-like object keys sort first, so ordered choices arrive as pairs.
  const select = (choices, value = "") => {
    const entries = Array.isArray(choices) ? [...choices] : Object.entries(choices);
    if (value !== "" && !entries.some(([key]) => key === String(value))) entries.push([String(value), String(value)]);
    return el(
      "select",
      {},
      entries.map(([key, title]) =>
        el("option", {
          value: key,
          text: title,
          selected: String(value) === key,
        }),
      ),
    );
  };
  const choiceEntries = ({ choices, choice_order: order = [] }) =>
    Object.entries(choices || {}).sort(([a], [b]) => order.indexOf(a) - order.indexOf(b));
  const textValue = (value) =>
    value == null
      ? ""
      : typeof value === "object"
        ? JSON.stringify(value)
        : String(value);
  let dialogSubmit = null;
  let returnFocus = null;
  let returnRecord = null;
  let recordEditor = false;
  let presentationMode = "dialog";
  let initialized = false;
  let dialogGeneration = 0;
  let dialogSession = null;
  let pendingDialog = null;
  let savingDialog = null;
  const fieldOwners = new WeakMap();
  function fieldOwner(node) {
    const initial = captureDialog();
    return () => (fieldOwners.get(node) || initial)();
  }
  function captureDialogIntent() {
    const generation = dialogGeneration;
    return () => generation === dialogGeneration;
  }
  function captureDialog() {
    const generation = dialogGeneration, session = dialogSession;
    const refresh = refreshGeneration, navigation = navigationGeneration;
    return () => session
      ? session === dialogSession && (session.independent || (session.refresh === refreshGeneration && session.navigation === navigationGeneration))
      : generation === dialogGeneration && refresh === refreshGeneration && navigation === navigationGeneration;
  }
  function beginDialog(independent = false) {
    const generation = ++dialogGeneration;
    const session = pendingDialog = { independent, refresh: refreshGeneration, navigation: navigationGeneration };
    return () => pendingDialog === session && generation === dialogGeneration && (independent || (session.refresh === refreshGeneration && session.navigation === navigationGeneration));
  }
  function rebindDialog(session) {
    if (session && session === dialogSession) {
      session.refresh = refreshGeneration;
      session.navigation = navigationGeneration;
    }
  }
  function clearDialog() {
    closeDialog(false);
    $("#vf-dialog-title").textContent = "";
    $("#vf-dialog-body").replaceChildren();
    $("#vf-dialog-submit").hidden = true;
  }
  function clearObsoleteDialog() {
    if (pendingDialog && !pendingDialog.independent && (pendingDialog.refresh !== refreshGeneration || pendingDialog.navigation !== navigationGeneration)) pendingDialog = null;
    if (dialogSession && !dialogSession.independent && !captureDialog()()) {
      if (pendingDialog?.independent) {
        dialogSession = null; dialogSubmit = null;
        $("#vf-dialog").close(); $("#vf-dialog-body").replaceChildren();
        syncEditorState();
      } else clearDialog();
    }
  }
  async function refreshDialog(message) {
    const session = dialogSession, current = captureDialogIntent();
    $("#vf-dialog-submit").textContent = "Retry refresh";
    $("#vf-dialog-body").querySelectorAll("input,select,textarea,button").forEach(node => { node.disabled = true; });
    return init(() => { if (current()) notify(message); }, session);
  }
  async function dialogRequest(operation, data, ownsDialog) {
    try { return await request(operation, data); }
    catch (error) { if (ownsDialog()) { pendingDialog = null; throw error; } }
  }
  function canLeaveRecord() {
    return !$("#vf-dialog").open ||
      !$("#vf-dialog-body").querySelector('[data-record-dirty="true"]') ||
      window.confirm(`Discard the unsaved changes to this ${recordEditor ? "record" : "object"}?`);
  }
  function syncEditorState() {
    const dialog = $("#vf-dialog"), open = recordEditor && dialog.open;
    $("#vf-workspace")?.setAttribute("data-record-editor", open ? presentationMode : "closed");
    const id = $("#vf-dialog-body").querySelector(".vf-record-form")?.getAttribute("data-record-id");
    $("#vf-content")?.querySelectorAll("[data-record]").forEach(row => {
      const editing = !!open && row.getAttribute("data-record") === id;
      row.toggleAttribute("data-editing", editing);
      if (editing) row.setAttribute("aria-current", "true");
      else row.removeAttribute("aria-current");
    });
    // The side panel leaves the table live, where a new action would abandon a pending save.
    const saving = dialog.open && !!savingDialog && savingDialog === dialogSession;
    for (const region of [$(".vf-header"), $("#vf-content")]) region?.toggleAttribute("inert", saving);
    syncScrollCue();
  }
  function syncScrollCue() {
    const wrap = document.querySelector("#vf-content .vf-table-wrap");
    if (wrap) wrap.toggleAttribute("data-scroll-more", wrap.scrollLeft + wrap.clientWidth < wrap.scrollWidth - 1);
  }
  function presentDialog() {
    const dialog = $("#vf-dialog");
    const mode = recordEditor ? (window.innerWidth >= 1360 ? "panel" : "page") : "dialog";
    if (dialog.open && presentationMode === mode) { syncEditorState(); return; }
    const active = document.activeElement;
    if (dialog.open) dialog.close();
    presentationMode = mode;
    dialog.setAttribute("data-presentation", mode);
    const back = dialog.querySelector(".vf-dialog-header [data-close]");
    if (back) {
      if (mode === "page") {
        const svg = "http://www.w3.org/2000/svg", icon = document.createElementNS(svg, "svg"), path = document.createElementNS(svg, "path");
        icon.setAttribute("viewBox", "0 0 16 16"); icon.setAttribute("aria-hidden", "true"); icon.setAttribute("focusable", "false");
        path.setAttribute("d", "M10 3 5 8l5 5");
        icon.append(path);
        back.replaceChildren(icon, "Back to records");
      } else back.textContent = "×";
      back.setAttribute("aria-label", mode === "page" ? "Back to records" : mode === "panel" ? "Close editor" : "Close dialog");
      back.classList.toggle("vf-record-back", mode === "page");
    }
    if (mode === "panel") dialog.show();
    else dialog.showModal();
    syncEditorState();
    if (active && dialog.contains(active)) active.focus({ preventScroll: true });
  }
  window.addEventListener?.("resize", () => { if (recordEditor && $("#vf-dialog").open) presentDialog(); else syncScrollCue(); });
  $("#vf-dialog").addEventListener("keydown", event => {
    if (event.key === "Escape" && !event.defaultPrevented && presentationMode === "panel" && $("#vf-dialog").open) {
      event.preventDefault(); closeDialog();
    }
  });
  function openDialog(title, body, submit, saveLabel = "Save", independent = false, record = false) {
    if (!canLeaveRecord()) { pendingDialog = null; return false; }
    beginDialog(independent);
    dialogSession = pendingDialog; pendingDialog = null;
    const generation = dialogGeneration;
    if (!$("#vf-dialog").open || !returnFocus || !$("#vf-dialog").contains(document.activeElement)) {
      returnFocus = document.activeElement;
      returnRecord = returnFocus?.closest?.("[data-record]")?.getAttribute("data-record");
    }
    recordEditor = record;
    $("#vf-dialog-title").textContent = title;
    $("#vf-dialog-body").replaceChildren(body);
    const current = captureDialog();
    [body, ...body.querySelectorAll("*")].forEach(node => fieldOwners.set(node, current));
    $("#vf-dialog-submit").textContent = saveLabel;
    $("#vf-dialog-submit").hidden = !submit;
    $("#vf-dialog-submit").disabled = false;
    dialogSubmit = submit ? () => {
      if (!current() || submit.busy) throw abandoned;
      pendingDialog = null; ++dialogGeneration;
      return submit({ ...owned(current), control: $("#vf-dialog-submit") });
    } : null;
    presentDialog();
    const focused = document.activeElement;
    setTimeout(
      () => generation === dialogGeneration && document.activeElement === focused &&
        $("#vf-dialog-body")
          .querySelector(record ? "input,select,textarea" : "input,select,textarea,button")
          ?.focus(),
      0,
    );
    return true;
  }
  function closeDialog(restoreFocus = true, confirmed = false) {
    if (restoreFocus !== false && !confirmed && !canLeaveRecord()) return false;
    ++dialogGeneration;
    dialogSession = null; pendingDialog = null;
    dialogSubmit = null;
    $("#vf-dialog").close();
    syncEditorState();
    const target = returnFocus?.isConnected ? returnFocus :
      $("#vf-content")?.querySelector(`[data-record="${returnRecord}"] .vf-cell`) || $('[aria-label="Search records"]');
    if (restoreFocus !== false) target?.focus();
  }
  function clearFieldError(field) {
    const message = field.querySelector(".vf-field-error");
    if (!message) return;
    const control = field.querySelector('[aria-invalid="true"]');
    if (control) {
      control.removeAttribute("aria-invalid");
      const descriptions = (control.getAttribute("aria-describedby") || "").split(" ").filter(id => id && id !== message.id);
      if (descriptions.length) control.setAttribute("aria-describedby", descriptions.join(" "));
      else control.removeAttribute("aria-describedby");
    }
    message.remove();
  }
  $("#vf-dialog").addEventListener("cancel", event => {
    event.preventDefault();
    closeDialog();
  });
  $("#vf-dialog")
    .querySelectorAll("[data-close]")
    .forEach((node) => node.addEventListener("click", closeDialog));
  $("#vf-dialog-form").addEventListener("submit", async (event) => {
    event.preventDefault();
    if (!dialogSubmit) return;
    const session = dialogSession;
    let generation;
    const submit = $("#vf-dialog-submit");
    submit.disabled = true;
    clearNotice();
    $("#vf-dialog-body").querySelector(".vf-dialog-error")?.remove();
    $("#vf-dialog-body").querySelectorAll("[data-vf-field]").forEach(clearFieldError);
    try {
      const completion = dialogSubmit();
      generation = dialogGeneration;
      savingDialog = session; syncEditorState();
      await completion;
      if (generation === dialogGeneration && session === dialogSession) closeDialog();
    } catch (error) {
      if (error === abandoned || generation !== dialogGeneration) return;
      const summary = el("div", {
          class: "vf-alert vf-error vf-dialog-error",
          role: "alert",
          tabindex: -1,
          text: error.message,
        });
      $("#vf-dialog-body").prepend(summary);
      let first = null;
      const fields = [...$("#vf-dialog-body").querySelectorAll("[data-vf-field]")];
      for (const [index, item] of (error.fields || []).entries()) {
        const field = fields.find(node => node.getAttribute("data-vf-field") === item.field);
        const control = field?.querySelector("input,select,textarea,button");
        if (!control || field.querySelector(".vf-field-error")) continue;
        const id = `vf-field-error-${index}`;
        field.append(el("small", { class: "vf-field-error", id, text: item.message }));
        control.setAttribute("aria-invalid", "true");
        control.setAttribute("aria-describedby", [control.getAttribute("aria-describedby"), id].filter(Boolean).join(" "));
        first ||= control;
      }
      const panel = first?.closest('[role="tabpanel"][hidden]');
      if (panel) document.getElementById(panel.getAttribute("aria-labelledby"))?.click();
      (first || summary).focus();
    } finally {
      if (generation !== undefined && session === dialogSession) {
        submit.disabled = false;
        savingDialog = null; syncEditorState();
      }
    }
  });
  async function init(onApplied = null, sourceDialog = null) {
    const generation = ++refreshGeneration;
    const dialogIntent = dialogGeneration;
    ++navigationGeneration;
    ++state.generation;
    rebindDialog(sourceDialog);
    refreshing = true;
    let objects;
    try { objects = await request("objects"); }
    catch (error) {
      if (generation !== refreshGeneration) return false;
      refreshing = false;
      showFailure("Your workspace could not be loaded", "Check your connection, then try again.", () => init());
      throw error;
    }
    if (generation !== refreshGeneration) return false;
    refreshing = false;
    state.objects = objects;
    clearObsoleteDialog();
    const nav = $("#vf-objects");
    const summary = el("summary", { class: "vf-object-current", text: "Choose an object", "aria-label": "Switch object" });
    const picker = el("details", { class: "vf-object-switcher vf-disclosure", name: "vf-navigation" });
    const choices = state.objects.map(object => {
      const node = button(object.label, safe(() => {
        picker.open = false;
        summary.focus();
        return choose(object.slug);
      }));
      node.dataset.object = object.slug;
      return node;
    });
    const search = input("", "search", { "aria-label": "Find an object", placeholder: "Find an object…" });
    search.addEventListener("input", () => {
      choices.forEach(node => { node.hidden = !node.textContent.toLowerCase().includes(search.value.toLowerCase()); });
    });
    picker.append(summary, el("div", { class: "vf-navigation-menu vf-object-options" }, [search, ...choices]));
    picker.hidden = !state.objects.length;
    const create = $("#vf-create-object");
    create.remove();
    nav.replaceChildren(picker);
    if (config.configure)
      nav.append(
        navigationMenu("Manage", "vf-workspace-tools vf-object-actions", [
          create,
          button("Background jobs", safe(() => jobsDialog())),
          button("Field indexes", safe(indexDialog)),
          config.configurationUrl
            ? el("a", { href: config.configurationUrl, text: "Configuration transfer" })
            : button("Configuration transfer", safe(() => premium.configuration ? premium.configuration() : configurationExport())),
          el("a", { href: "edit.php?post_type=acf-field-group", text: "ACF field groups" }),
          el("a", { href: "options-general.php?page=acf-validated-field", text: "Settings" }),
        ]),
      );
    else nav.append(create);
    $("#vf-create-object").hidden = !config.configure;
    if (state.objects.length) {
      const params = new URLSearchParams(location.search);
      const candidates = initialized
        ? [state.object?.slug, params.get("object")]
        : [params.get("object"), state.object?.slug];
      const startup = !initialized;
      initialized = true;
      const target = candidates.find(
        slug => state.objects.some(object => object.slug === slug),
      );
      let current = await choose(target || state.objects[0].slug, sourceDialog);
      if (!current) return true;
      if (startup && params.has("record") && dialogIntent === dialogGeneration) {
        let record;
        try { record = await request("record", { id: Number(params.get("record")) }); }
        catch (error) { if (!current() || dialogIntent !== dialogGeneration) return true; throw error; }
        if (!current() || dialogIntent !== dialogGeneration) return true;
        if (!state.objects.some(object => object.slug === record.object))
          throw new Error("The linked record is no longer available in this workspace.");
        if (record.object !== state.object.slug) current = await choose(record.object);
        if (!current || dialogIntent !== dialogGeneration) return true;
        const recordOwner = await recordDialog(record, {}, current);
        if (!recordOwner || !recordOwner()) return true;
        history.replaceState(
          null,
          "",
          location.pathname + "?page=validated-field-workspace",
        );
      }
    } else {
      initialized = true;
      state.object = null;
      state.query = { page: 1, per_page: 20 };
      state.rows = [];
      state.columns = [];
      state.availableColumns = [];
      state.views = [];
      state.view = "";
      state.selected.clear();
      $("#vf-title").textContent = "";
      $("#vf-subtitle").textContent = "";
      $("#vf-header-actions").replaceChildren();
      if (onApplied) onApplied();
      if ((!dialogSession?.independent && !pendingDialog?.independent) || (sourceDialog && dialogSession === sourceDialog)) clearDialog();
      $("#vf-content").setAttribute("aria-busy", "false");
      $("#vf-content").replaceChildren(
        el("div", { class: "vf-empty" }, [
          el("h2", { text: "Build your first object" }),
          el("p", {
            text: "An object defines a type of record, such as a contact or project.",
          }),
          config.configure
            ? el("div", { class: "vf-empty-actions" }, [
                button("Create an object", safe(() => designer()), true),
                el("a", { class: "vf-button", href: "options-general.php?page=acf-validated-field#vf-wordpress-tables", text: "Set up a table for existing content" }),
                ...starterTemplates.map(template => button(`Start with ${template.label}`, safe(() => designer("", template)))),
              ])
            : el("p", {
                text: "Ask an administrator to add an object or set up a table.",
              }),
        ]),
      );
    }
    if (state.object && onApplied) onApplied();
    return true;
  }
  function showFailure(title, hint, retry, toolbar = false) {
    const content = $("#vf-content");
    const again = button("Try again", safe(async () => {
      try { await retry(); }
      finally { if (document.activeElement === document.body) content.querySelector("input,button")?.focus(); }
    }), true);
    const results = el("div", {}, [el("div", { class: "vf-empty" }, [el("h2", { text: title }), el("p", { text: hint }), again])]);
    content.setAttribute("aria-busy", "false");
    content.replaceChildren(...(toolbar ? [recordToolbar(results)] : []), results);
  }
  async function choose(slug, sourceDialog = null) {
    const object = state.objects.find((object) => object.slug === slug);
    // An independent dialog stays open across navigation, so its draft is safe.
    if (!object || (!dialogSession?.independent && !canLeaveRecord())) return false;
    ++navigationGeneration;
    ++state.generation;
    rebindDialog(sourceDialog);
    clearObsoleteDialog();
    state.object = object;
    const current = beginTable();
    state.query = { page: 1, per_page: 20 };
    state.view = "";
    state.rows = [];
    state.selected.clear();
    shown = null;
    $("#vf-feedback").replaceChildren();
    $("#vf-content").setAttribute("aria-busy", "true");
    $("#vf-content").replaceChildren(el("div", { class: "vf-empty", text: "Loading records…" }));
    $("#vf-title").textContent = state.object.label;
    $(".vf-object-current").textContent = state.object.label;
    $(".vf-object-current").setAttribute("aria-label", "Switch object, current: " + state.object.label);
    $(".vf-object-switcher").open = false;
    $("#vf-subtitle").textContent =
      `Manage ${state.object.label.toLowerCase()} and keep every change validated.`;
    $("#vf-objects")
      .querySelectorAll("button")
      .forEach((node) =>
        node.setAttribute("aria-current", String(node.dataset.object === slug)),
      );
    const actions = [];
    if (state.object.can_create)
      actions.push(
        button(
          `+ New ${state.object.singular}`,
          safe(() => recordDialog()),
          true,
        ),
      );
    $(".vf-edit-object")?.remove();
    if (config.configure && !state.object.native_table) {
      const edit = button("Edit object", safe(() => designer(slug)));
      edit.classList.add("vf-edit-object");
      $(".vf-workspace-tools .vf-navigation-menu").prepend(edit);
    }
    $("#vf-header-actions").replaceChildren(...actions);
    let ready = false;
    try {
      const [views, preferences] = await Promise.all([
        premium.views ? premium.views(slug) : Promise.resolve([]),
        request("table_preferences", { object: slug, include_available: true }),
      ]);
      if (!current()) return false;
      // Older servers return only personal preferences.
      const columns = preferences.available_columns ?? await request("columns", { object: slug });
      if (!current()) return false;
      state.availableColumns = columns;
      state.columns = preferences.columns || columns;
      state.stickyHeader = preferences.sticky_header !== false;
      state.views = views;
      ready = true;
      await premium.applyDefault?.(current);
      if (!current()) return false;
      await load(current);
    } catch (error) {
      if (!current()) return false;
      showFailure("Records could not be loaded", ready ? "Try again, or use the filters to narrow the list." : "Check your connection, then try again.", () => choose(slug), ready);
      throw error;
    }
    return current() ? current : false;
  }
  async function load(current = captureTable(), results = null, query = state.query, presentation = null) {
    if (!current()) return false;
    const generation = ++state.generation;
    $("#vf-content").setAttribute("aria-busy", "true");
    try {
      const result = await request("query", {
        object: state.object.slug,
        query,
        columns: (presentation?.columns ?? state.columns).map(({ field, label, width, formatter }) => ({ field, ...(label ? { label } : {}), ...(width ? { width } : {}), ...(formatter ? { formatter } : {}) })),
      });
      if (generation !== state.generation || !current()) return false;
      if (presentation) {
        state.columns = presentation.columns;
        state.view = presentation.view;
      }
      state.query = { ...query, page: result.page };
      state.rows = result.items;
      state.selected.clear();
      renderList(result, results);
      return true;
    } catch (error) {
      if (generation === state.generation && current()) throw error;
    } finally {
      if (generation === state.generation) $("#vf-content").setAttribute("aria-busy", "false");
    }
    return false;
  }
  // Keep a proposed query out of the applied state until its rows arrive.
  function loadQuery(current, query, presentation) {
    return load(current, shown?.results, query, presentation);
  }
  function recordToolbar(results) {
    const current = captureNavigation();
    const search = input(state.query.search || "", "search", {
      "aria-label": "Search records",
      placeholder: "Search records…",
    });
    let timer;
    search.addEventListener("input", () => {
      clearTimeout(timer);
      $("#vf-feedback").replaceChildren();
      const intent = beginTable(current);
      timer = setTimeout(
        safe(async () => {
          if (!intent()) return;
          // Keep the live input, selection and keyboard focus during a search.
          await load(intent, results, { ...state.query, search: search.value, page: 1 });
        }),
        350,
      );
    });
    const primary = el("div", { class: "vf-toolbar-primary" }, [
      button("Filters", navigationAction(filtersDialog), false, "filter"),
      button("Columns", navigationAction(columnsDialog), false, "columns"),
    ]);
    const toolbar = el("div", { class: "vf-toolbar" }, [search, primary]);
    const secondary = el("div", { class: "vf-toolbar-secondary" });
    if (state.object.can_create) secondary.append(button("Quick Add", navigationAction(quickAdd)));
    premium.toolbar?.(secondary);
    if (state.object.can_export)
      secondary.append(
        button(
          "Export CSV",
          safe(async () => {
            const table = captureTable(), dialog = captureDialog();
            const { request } = owned(() => current() && table() && dialog());
            const file = await request("export_csv", {
              object: state.object.slug,
              query: state.query,
              columns: state.columns.map(({ field }) => ({ field })),
            });
            download(file);
            notify(`Exported ${file.total} records.`);
          }),
        ),
      );
    const savedView = secondary.querySelector('select[aria-label="Saved view"]');
    if (savedView) toolbar.insertBefore(savedView, primary);
    if (secondary.childElementCount) {
      const more = el("details", { class: "vf-toolbar-more" }, [
        el("summary", { class: "vf-button", text: "More actions" }), secondary,
      ]);
      toolbar.append(more);
    }
    const layout = el("div", { class: "vf-layout-switch", role: "group", "aria-label": "Record layout" });
    for (const [value, text] of [["cards", "Cards"], ["table", "Table"]]) {
      const choice = button(text, navigationAction(() => {
        state.layout = value;
        results.querySelector(".vf-records")?.setAttribute("data-layout", value);
        for (const item of layout.children) item.setAttribute("aria-pressed", String(item === choice));
        choice.focus();
        syncScrollCue();
      }), false, value);
      choice.setAttribute("aria-pressed", String(state.layout === value));
      layout.append(choice);
    }
    toolbar.append(layout);
    return toolbar;
  }
  // Paging can supersede a queued search. Only replace unapplied text.
  function syncSearch() {
    const search = $('#vf-content [aria-label="Search records"]');
    const applied = state.query.search || "";
    if (search.value !== applied) search.value = applied;
  }
  let shown = null;
  function renderList(result, results = null) {
    const current = captureNavigation();
    if (!results?.isConnected) {
      results = el("div");
      $("#vf-content").replaceChildren(recordToolbar(results), results);
    } else syncSearch();
    shown = { result, results };
    const all = input("", "checkbox", { "aria-label": "Select current page" });
    const selectionCount = el("span", { role: "status" });
    const selection = el("div", { class: "vf-selection-status" }, [
      selectionCount,
      button("Clear selection", () => {
        state.selected.clear();
        $("#vf-content").querySelectorAll("[data-row-select]").forEach((node) => (node.checked = false));
        updateSelection();
        all.focus();
      }),
    ]);
    function updateSelection() {
      const onPage = state.rows.filter((row) => state.selected.has(row.id)).length;
      all.checked = state.rows.length > 0 && onPage === state.rows.length;
      all.indeterminate = onPage > 0 && !all.checked;
      selectionCount.textContent = `${state.selected.size} selected`;
      selection.hidden = !state.selected.size;
    }
    all.addEventListener("change", () => {
      state.selected.clear();
      if (all.checked) state.rows.forEach((row) => state.selected.add(row.id));
      $("#vf-content")
        .querySelectorAll("[data-row-select]")
        .forEach((node) => (node.checked = all.checked));
      updateSelection();
    });
    const cardFields = state.columns.filter((item) => item.field !== "title").slice(0, 2);
    const primarySort = Array.isArray(state.query.sort) ? state.query.sort[0] : state.query.sort;
    const ascending = primarySort?.direction?.toLowerCase() === "asc";
    const head = el("tr", {}, [
      el("th", {}, [all]),
      ...state.columns.map((column) => {
        const title = column.sortable
          ? el("button", {
              class: "vf-sort",
              type: "button",
              text:
                column.label +
                (primarySort?.field === column.field
                  ? ascending
                    ? " ↑"
                    : " ↓"
                  : ""),
              onclick: safe(async () => {
                const intent = beginTable(current);
                if (!intent()) return;
                const sort = {
                  field: column.field,
                  direction:
                    primarySort?.field === column.field && ascending
                      ? "desc"
                      : "asc",
                };
                if (await loadQuery(intent, { ...state.query, sort, page: 1 }) && document.activeElement === document.body)
                  $(`#vf-content th[data-field="${column.field}"] .vf-sort`).focus({ preventScroll: true });
              }),
            })
          : el("span", { text: column.label });
        const header = el(
          "th",
          {
            scope: "col",
            "aria-sort": primarySort?.field === column.field ? (ascending ? "ascending" : "descending") : "none",
            "data-field": column.field,
            draggable: "true",
            ...(column.width ? { style: `width:${column.width}` } : {}),
          },
          [title],
        );
        columnHeader(header, column, current);
        return header;
      }),
      el("th", { scope: "col", text: "Actions" }),
    ]);
    const tbody = el(
      "tbody",
      {},
      state.rows.map((row) => {
        const check = input("", "checkbox", {
          "aria-label": `Select ${row.title || row.id}`,
          "data-row-select": row.id,
          checked: state.selected.has(row.id),
        });
        check.addEventListener("change", () => {
          if (check.checked) state.selected.add(row.id);
          else state.selected.delete(row.id);
          updateSelection();
        });
        return el("tr", { "data-record": row.id }, [
          el("td", { class: "vf-row-selection" }, [check]),
          ...state.columns.map((column) => {
            const value =
              column.field in row
                ? row[column.field]
                : row.fields[column.field];
            const display = row.display?.[column.field] ?? textValue(value);
            const cell = el("td", { title: display, "data-field": column.field, "data-label": column.label, class: cardFields.includes(column) ? "vf-card-meta" : "" });
            if (column.field === "title")
              cell.append(
                el("button", {
                  type: "button",
                  class: "vf-cell",
                  text: textValue(value) || "(Untitled)",
                  onclick: navigationAction(() => recordDialog(row)),
                }),
              );
            else if (column.editable && (freeScalar(state.object.fields[column.field]) || premium.inline))
              cell.append(
                el("button", {
                  type: "button",
                  class: "vf-cell",
                  text: display || "—",
                  title: "Edit value",
                  onclick: navigationAction(() => freeScalar(state.object.fields[column.field]) ? scalarEdit(row, column) : premium.inline(row, column)),
                }),
              );
            else cell.textContent = display || "—";
            premium.formatCell?.(cell, row, column);
            return cell;
          }),
          el("td", { class: "vf-row-open" }, [
            button(
              "Open",
              navigationAction(() => recordDialog(row)),
              false,
              "open",
            ),
          ]),
        ]);
      }),
    );
    const filters = state.query.filters;
    const filtered = Array.isArray(filters) ? filters.length : filters?.conditions?.length;
    const filterStatus = filtered && el("div", { class: "vf-applied-filters" }, [
      el("strong", { text: "Filters applied" }),
      button("Clear filters", navigationAction(async () => {
        const intent = beginTable(current);
        if (await load(intent, results, { ...state.query, filters: [], page: 1 }) && intent()) {
          $('.vf-toolbar [data-icon="filter"]').focus();
        }
      })),
    ]);
    const empty = !state.rows.length && el("div", { class: "vf-empty vf-results-empty" }, [
      el("h2", { text: "No records to show" }),
      el("p", { text: state.query.search ? `No results for “${state.query.search}”. Try a different search or clear it.` : filtered ? "No records match these filters. Edit or clear them to see more records." : "There are no records to display yet." }),
      state.query.search ? button("Clear search", navigationAction(async () => {
        const intent = beginTable(current);
        if (await loadQuery(intent, { ...state.query, search: "", page: 1 }) && intent()) $('[aria-label="Search records"]').focus();
      })) : null,
    ]);
    const changePage = page => navigationAction(async event => {
      const trigger = event.currentTarget;
      const hadFocus = document.activeElement === trigger;
      const intent = beginTable(current);
      previous.disabled = next.disabled = true;
      $("#vf-feedback").replaceChildren();
      try {
        await load(intent, results, { ...state.query, page });
      } finally {
        previous.disabled = result.page <= 1;
        next.disabled = result.page >= result.total_pages;
        // Disabling a focused button may blur it before the new pager arrives.
        if (hadFocus && intent() && (document.activeElement === document.body || document.activeElement === trigger)) {
          const pager = results.querySelector(".vf-pagination");
          const direction = trigger === next ? "last-child" : "first-child";
          const target = pager.querySelector(`button:${direction}:enabled`) ||
            pager.querySelector("button:enabled") || pager.querySelector("[tabindex]");
          target.focus();
        }
      }
    }, current);
    const previous = button("Previous", changePage(result.page - 1));
    previous.disabled = result.page <= 1;
    const next = button("Next", changePage(result.page + 1));
    next.disabled = result.page >= result.total_pages;
    updateSelection();
    results.replaceChildren(
      ...(filterStatus ? [filterStatus] : []),
      el("div", { class: "vf-table-wrap vf-records", "data-layout": state.layout, onscroll: syncScrollCue }, [
        el("table", { class: `vf-table${state.stickyHeader ? " vf-sticky-header" : ""}` }, [el("thead", {}, [head]), tbody]),
      ]),
      ...(empty ? [empty] : []),
      selection,
      el("div", { class: "vf-pagination" }, [
        el("span", { text: result.total === 1 ? "1 record" : `${result.total} records` }),
        el("div", {}, [
          previous,
          el("span", {
            tabindex: "-1",
            text: `Page ${result.page} of ${Math.max(1, result.total_pages)}`,
          }),
          next,
        ]),
      ]),
      ...(premium.metrics ? [premium.metrics(result)] : []),
    );
    syncEditorState();
  }
  function freeScalar(definition) {
    if (!definition) return false;
    const field = ["validated_field", "validated"].includes(definition.type) ? { ...definition, ...definition.sub_field } : definition;
    return !definition.formula && !definition.rollup && !field.multiple && !field.relationship && ["text", "textarea", "number", "range", "email", "url", "password", "true_false", "date_picker", "date_time_picker", "time_picker", "color_picker"].includes(field.type);
  }
  function scalarEdit(row, column) {
    const definition = state.object.fields[column.field];
    const field = ["validated_field", "validated"].includes(definition.type) ? { ...definition, ...definition.sub_field } : definition;
    const control = fieldControl(field, row.fields[column.field]);
    openDialog(`Edit ${column.label}`, label(column.label, control.node), mutation(({ request }) => request("inline_update", { id: row.id, field: column.field, value: control.read(), version: row.version }), async ({ load }) => { await load(); notify("Value updated."); }));
  }
  function quickAdd() {
    const title = input("", "text", { "aria-label": "Title" });
    const body = el("div", {}, [label("Title", title)]);
    const controls = {};
    const changed = new Set();
    Object.entries(state.object.fields).forEach(([name, field]) => {
      if (!freeScalar(field) || field.editable === false || field.readonly || field.disabled) return;
      const native = ["validated_field", "validated"].includes(field.type) ? { ...field, ...field.sub_field } : field;
      const control = fieldControl(native, field.default_value ?? null);
      controls[name] = control;
      for (const type of ["input", "change"]) control.node.addEventListener(type, () => changed.add(name));
      body.append(label(field.label || name, control.node));
    });
    body.append(el("p", { class: "vf-help", text: "Use the full record form for media, choice fields, relationships, and grouped fields." }));
    openDialog("Quick Add", body, mutation(async ({ request }) => {
      const fields = Object.fromEntries([...changed].map(name => [name, controls[name].read()]));
      return request("quick_add", { object: state.object.slug, payload: { title: title.value, fields } });
    }, async ({ load }) => { await load(); notify("Record added."); }), "Add record");
  }
  // Preference writes replace each other. Send them in order and skip any superseded while waiting.
  const columnWrites = new Map();
  function writePersonalColumns(columns, sticky, send = request) {
    const object = state.object.slug;
    const preferences = { columns: columns.map(({ field, width }) => ({ field, ...(width ? { width } : {}) })), sticky_header: sticky };
    const latest = () => columnWrites.get(object) === settled;
    const write = Promise.resolve(columnWrites.get(object)).then(() => {
      if (!latest()) throw abandoned;
      return send("save_table_preferences", { object, preferences });
    }).catch(error => { throw latest() ? error : abandoned; });
    const settled = write.catch(() => {});
    columnWrites.set(object, settled);
    return write;
  }
  async function applyPersonalColumns({ current, wait }, saved) {
    const source = ({ field, formatter }) => `${field}|${formatter || ""}`, loaded = new Set(state.columns.map(source));
    state.stickyHeader = saved.sticky_header;
    if (!shown || saved.columns.some(column => !loaded.has(source(column))))
      return wait(loadQuery(current, state.query, { columns: saved.columns, view: state.view }));
    state.columns = saved.columns;
    renderList(shown.result, shown.results);
  }
  function keepColumns(columns, intent) {
    state.columns = columns;
    writePersonalColumns(columns, state.stickyHeader).catch(error => {
      if (error !== abandoned && intent()) notify(`Your column layout was not saved. ${error.message}`, true);
    });
  }
  let draggedColumn = "";
  function columnHeader(header, column, current) {
    header.addEventListener("dragstart", event => { draggedColumn = column.field; event.dataTransfer?.setData("text/plain", column.field); });
    header.addEventListener("dragover", event => event.preventDefault());
    header.addEventListener("drop", event => {
      event.preventDefault();
      if (!current()) return;
      const from = state.columns.findIndex(item => item.field === draggedColumn);
      const to = state.columns.findIndex(item => item.field === column.field);
      draggedColumn = "";
      if (from < 0 || to < 0 || from === to) return;
      const columns = [...state.columns]; const [moved] = columns.splice(from, 1); columns.splice(to, 0, moved);
      keepColumns(columns, beginTable(current));
      renderList(shown.result, shown.results);
    });
    let width = column.width || "";
    const bounded = pixels => Math.min(1200, Math.max(40, Math.round(pixels)));
    const measured = () => bounded(header.getBoundingClientRect().width || parseInt(width, 10) || 160);
    const handle = el("span", { class: "vf-column-resize", role: "separator", tabindex: 0, "aria-orientation": "vertical", "aria-label": `Resize ${column.label}`, "aria-valuemin": 40, "aria-valuemax": 1200, "aria-valuenow": measured() });
    const size = pixels => { header.style.width = `${pixels}px`; handle.setAttribute("aria-valuenow", pixels); };
    const resize = (pixels, intent) => {
      if (!intent()) return;
      size(pixels);
      width = `${pixels}px`;
      keepColumns(state.columns.map(item => item.field === column.field ? { ...item, width } : item), intent);
      syncSearch();
    };
    handle.addEventListener("keydown", event => {
      if (!["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)) return;
      event.preventDefault(); event.stopPropagation();
      resize(event.key === "Home" ? 40 : event.key === "End" ? 1200 : bounded(measured() + (event.key === "ArrowRight" ? 10 : -10)), beginTable(current));
    });
    handle.addEventListener("pointerdown", event => {
      event.preventDefault(); event.stopPropagation();
      const intent = beginTable(current);
      const x = event.clientX, start = measured(); let pixels = start;
      const move = e => { pixels = bounded(start + e.clientX - x); size(pixels); };
      const stop = () => { document.removeEventListener("pointermove", move); document.removeEventListener("pointerup", end); document.removeEventListener("pointercancel", cancel); };
      const end = () => { stop(); resize(pixels, intent); };
      const cancel = () => { stop(); size(start); header.style.width = width; };
      document.addEventListener("pointermove", move); document.addEventListener("pointerup", end); document.addEventListener("pointercancel", cancel);
    });
    header.append(handle);
  }
  // Repeated rows ask for the same choices at once, so they share one request.
  const lookups = new Map();
  const lookup = (operation, data) => {
    const key = JSON.stringify([operation, data]);
    if (!lookups.has(key)) lookups.set(key, request(operation, data).finally(() => lookups.delete(key)));
    return lookups.get(key);
  };
  function fieldControl(field, value) {
    const type = field.type;
    if (field.relationship?.object) {
      const multiple = type === "relationship" || !!field.multiple;
      const selected = (Array.isArray(value) ? value : [value])
        .map(Number)
        .filter((id) => Number.isSafeInteger(id) && id > 0);
      const node = el("select");
      node.setAttribute("aria-label", (field.label || "Related records") + " choices");
      const search = input("", "search", {
        "aria-label": "Search " + (field.label || "related records"),
        placeholder: "Search records…",
        maxlength: 200,
      });
      const feedback = el("small", { class: "vf-help", role: "status", "aria-live": "polite" });
      const container = el("div", {}, [search, node, feedback]);
      if (multiple) {
        node.multiple = true;
        node.size = 5;
      }
      if (!multiple)
        node.append(el("option", { value: "", text: "Choose a record…", selected: !selected.length }));
      // Keep known IDs even while choices load or a selected record is unreadable.
      // Titles come only from permission-checked query/read responses.
      const ownsField = fieldOwner(container);
      let options = new Map();
      selected.forEach((id) => {
        const option = el("option", { value: id, text: "Selected record #" + id, selected: true });
        options.set(id, option);
        node.append(option);
      });
      let generation = 0;
      let timer;
      const lookedUp = new Set();
      const loadChoices = (term, current) => {
        if (current !== generation || !ownsField()) return;
        feedback.textContent = "Searching records…";
        lookup("query", {
          object: field.relationship.object,
          query: { per_page: 100, ...(term ? { search: term } : {}) },
          columns: [],
        })
        .then(async (result) => {
          if (current !== generation || !ownsField()) return;
          // Take selection at response time, including edits made during the request.
          options = new Map([...node.selectedOptions]
            .filter((option) => option.value)
            .map((option) => [Number(option.value), option]));
          const returned = new Set();
          result.items.forEach((record) => {
            returned.add(record.id);
            if (options.has(record.id)) options.get(record.id).textContent = record.title || "#" + record.id;
            else {
              const option = el("option", { value: record.id, text: record.title || "#" + record.id, selected: false });
              options.set(record.id, option);
            }
          });
          const choices = [...options.values()];
          node.replaceChildren(
            ...(!multiple ? [el("option", { value: "", text: "Choose a record…", selected: !choices.some((option) => option.selected) })] : []),
            ...choices,
          );
          feedback.textContent = (result.total ?? result.items.length) > result.items.length
            ? `Showing the first ${result.items.length} matches. Refine your search for more records. Selected records are kept.`
            : `${result.items.length} matching records. Selected records are kept.`;
          await Promise.allSettled(selected.filter((id) => !returned.has(id) && !lookedUp.has(id)).map(async (id) => {
            lookedUp.add(id);
            const record = await lookup("record", { id });
            if (current === generation && ownsField() && record.id === id && record.object === field.relationship.object)
              if (options.has(id)) options.get(id).textContent = record.title || "#" + id;
          }));
        })
        .catch((error) => {
          if (current !== generation || !ownsField()) return;
          feedback.textContent = "Could not load choices. Your selections are still in the form.";
          notify(error.message, true);
        });
      };
      const find = (delay) => {
        clearTimeout(timer);
        clearNotice();
        const current = ++generation;
        timer = setTimeout(() => loadChoices(search.value, current), delay);
      };
      search.addEventListener("input", (event) => {
        event.stopPropagation();
        find(350);
      });
      search.addEventListener("keydown", (event) => {
        if (event.key !== "Enter") return;
        event.preventDefault();
        find(0);
      });
      search.addEventListener("change", (event) => event.stopPropagation());
      loadChoices("", ++generation);
      return {
        node: container,
        read: () =>
          multiple
            ? [...node.selectedOptions].map((option) => Number(option.value))
            : node.value
              ? Number(node.value)
              : null,
      };
    }
    if (type === "file" || type === "image") {
      let attachment = Number(value || 0);
      const summary = el("span", {class:"vf-help", text:attachment ? "Selected attachment #" + attachment : "No file selected"});
      const node = el("div", {class:"vf-toolbar"}, [summary]);
      const choose = button("Choose " + (type === "image" ? "image" : "file"), () => {
        const current = fieldOwner(node);
        if (!current()) return;
        if (!window.wp?.media) { notify("The WordPress media library could not load.", true); return; }
        const frame = window.wp.media({title:"Choose " + field.label, multiple:false, ...(type === "image" ? {library:{type:"image"}} : {})});
        frame.on("select", () => {if (!current()) return; const selected = frame.state().get("selection").first().toJSON();attachment=selected.id;summary.textContent=selected.filename || selected.title;node.dispatchEvent(new Event("change",{bubbles:true}));});
        frame.on("close", () => setTimeout(() => {if (current() && !$("#vf-dialog").open) presentDialog();}, 0));
        $("#vf-dialog").close(); frame.open();
      });
      choose.setAttribute("aria-label", "Choose " + (type === "image" ? "image" : "file"));
      node.append(choose, button("Remove",()=>{attachment=0;summary.textContent="No file selected";node.dispatchEvent(new Event("change",{bubbles:true}));}));
      return {node,read:()=>attachment || null};
    }
    if (type === "true_false") {
      const node = input("1", "checkbox", { checked: [true, 1, "1"].includes(value) });
      return { node, read: () => (node.checked ? 1 : 0) };
    }
    if (
      ["select", "radio", "button_group"].includes(type) &&
      !field.multiple &&
      field.choices
    ) {
      const node = select([["", "Choose…"], ...choiceEntries(field)], value ?? "");
      return { node, read: () => node.value };
    }
    if (type === "group") {
      const node = el("fieldset", { class: "vf-designer-row" });
      const controls = {};
      (field.sub_fields || []).forEach((child) => {
        const control = fieldControl(child, value?.[child.name]);
        controls[child.name] = control;
        node.append(label(child.label || child.name, control.node));
      });
      return {
        node,
        read: () =>
          Object.fromEntries(
            Object.entries(controls).map(([name, control]) => [
              name,
              control.read(),
            ]),
          ),
      };
    }
    if (type === "repeater" || type === "flexible_content") {
      const node = el("div");
      const rows = el("div");
      const layouts =
        type === "flexible_content"
          ? field.layouts || []
          : [{ name: "", label: "Row", sub_fields: field.sub_fields || [] }];
      const add = (rowValue = {}, layoutName = "") => {
        const layout =
          layouts.find(
            (item) => item.name === (rowValue.acf_fc_layout || layoutName),
          ) || layouts[0];
        if (!layout) return;
        const row = el("fieldset", { class: "vf-designer-row" });
        const controls = {};
        row.append(el("legend", { text: layout.label || "Row" }));
        layout.sub_fields.forEach((child) => {
          const control = fieldControl(child, rowValue[child.name]);
          controls[child.name] = control;
          row.append(label(child.label || child.name, control.node));
        });
        row.append(button("Remove row", () => {
          row.remove();
          node.dispatchEvent(new Event("change", { bubbles: true }));
        }));
        row.read = () => ({
          ...Object.fromEntries(
            Object.entries(controls).map(([name, control]) => [
              name,
              control.read(),
            ]),
          ),
          ...(type === "flexible_content"
            ? { acf_fc_layout: layout.name }
            : {}),
        });
        rows.append(row);
      };
      (Array.isArray(value) ? value : []).forEach((row) => add(row));
      node.append(rows);
      layouts.forEach((layout) =>
        node.append(
          button("+ " + (layout.label || "Add row"), () => {
            add({}, layout.name);
            node.dispatchEvent(new Event("change", { bubbles: true }));
          }),
        ),
      );
      return { node, read: () => [...rows.children].map((row) => row.read()) };
    }
    if (type === "checkbox" || (type === "select" && field.multiple)) {
      const node = el("fieldset", { class: "vf-designer-row" });
      const choices = choiceEntries(field).map(
        ([key, title]) => {
          const control = input(key, "checkbox", {
            checked: Array.isArray(value) && value.map(String).includes(key),
          });
          node.append(el("label", { class: "vf-check" }, [control, title]));
          return control;
        },
      );
      return {
        node,
        read: () =>
          choices
            .filter((control) => control.checked)
            .map((control) => control.value),
      };
    }
    const taxonomyList = type === "taxonomy" && ["checkbox", "multi_select"].includes(field.field_type ?? "checkbox");
    if (["gallery", "relationship", "link", "google_map"].includes(type) || field.multiple || taxonomyList) {
      const ids = ["gallery", "relationship", "post_object", "user", "taxonomy"].includes(type);
      const structured = type === "link" || type === "google_map";
      const node = el("div");
      const editor = el("textarea", {
        class: "vf-code",
        rows: 5,
        "aria-label": (field.label || type) + " JSON value",
      });
      editor.value = value == null || value === "" ? "" : JSON.stringify(value, null, 2);
      const help = ids
        ? 'Enter a JSON list of positive record or attachment IDs, for example [12, 34]. Leave blank to clear.'
        : type === "link"
          ? 'Enter a JSON object with url, optional title and target, for example {"url":"https://example.com","title":"Website"}. Leave blank to clear.'
          : type === "google_map"
            ? 'Enter a JSON object with numeric lat and lng coordinates and an optional address. Leave blank to clear.'
            : 'Enter a JSON list of values. Leave blank to clear.';
      node.append(editor, el("small", { class: "vf-help", text: help }));
      return {
        node,
        read: () => {
          if (!editor.value.trim()) return null;
          let next;
          try { next = JSON.parse(editor.value); }
          catch { throw new Error((field.label || type) + ": enter valid JSON."); }
          if (next === null) return null;
          if (structured) {
            if (typeof next !== "object" || Array.isArray(next)) throw new Error("Enter a structured JSON object.");
            if (type === "link" && (
              Object.keys(next).some((key) => !["url", "title", "target"].includes(key)) ||
              typeof next.url !== "string" ||
              (next.title !== undefined && typeof next.title !== "string") ||
              (next.target !== undefined && !["", "_blank", "_self"].includes(next.target))
            )) throw new Error("Enter a link with url, optional title and a valid target.");
            if (type === "google_map" && (
              !Number.isFinite(next.lat) || Math.abs(next.lat) > 90 ||
              !Number.isFinite(next.lng) || Math.abs(next.lng) > 180 ||
              (next.address !== undefined && typeof next.address !== "string")
            )) throw new Error("Enter map latitude from -90 to 90 and longitude from -180 to 180.");
          } else {
            if (!Array.isArray(next)) throw new Error("Enter a JSON list of values.");
            if (ids && next.some((id) => !Number.isSafeInteger(id) || id <= 0)) throw new Error("IDs must be positive integers.");
          }
          return next;
        },
      };
    }
    const htmlType =
      {
        number: "number",
        range: "number",
        email: "email",
        url: "url",
        password: "password",
        date_picker: "text",
      }[type] || "text";
    const node =
      type === "textarea" || type === "wysiwyg"
        ? el("textarea")
        : input("", htmlType);
    node.value = textValue(value);
    if (htmlType === "number") node.step = "any";
    if (field.mask && node.tagName === "INPUT" && ["text", "email", "url", "tel"].includes(htmlType) && window.jQuery?.fn.mask) {
      window.jQuery(node).mask(field.mask, { autoclear: field.mask_autoclear !== false, placeholder: field.mask_placeholder || "_" });
    }
    return {
      node,
      read: () =>
        htmlType === "number" && node.value !== ""
          ? Number(node.value)
          : node.value,
    };
  }
  async function recordDialog(record = null, initialFields = {}, current = captureNavigation()) {
    if (!current()) return false;
    const pending = beginDialog();
    let presentation = null;
    const ownsDialog = () => current() && (presentation ? presentation() : pending());
    const object = state.object;
    let descriptor;
    try {
      if (record) {
        record = await request("record", { id: record.id });
        if (!ownsDialog()) return false;
      }
      descriptor = await request("form", { object: object.slug, id: record?.id || 0 });
    } catch (error) { if (!ownsDialog()) return false; throw error; }
    if (!ownsDialog()) return false;
    const body = el("div", { class: "vf-record-form", "data-record-id": record?.id || 0 });
    const markDirty = () => body.setAttribute("data-record-dirty", "true");
    body.addEventListener("input", markDirty);
    body.addEventListener("change", markDirty);
    const title = input(record?.title || "");
    const status = select(
      {
        draft: "Draft",
        pending: "Pending review",
        publish: "Published",
        private: "Private",
      },
      record?.status || "draft",
    );
    title.disabled = !!record && !descriptor.can_update;
    status.disabled = !!record && !descriptor.can_update;
    body.append(
      el("div", { class: "vf-grid" }, [
        label("Record title", title),
        label("Status", status),
      ]),
    );
    const controls = {};
    const fieldNodes = {};
    Object.entries(descriptor.fields).forEach(([name, field]) => {
      const control = fieldControl(field, record ? record.fields[name] : (initialFields[name] ?? field.default_value));
      control.dirty = Object.hasOwn(initialFields, name);
      control.node.addEventListener("input", () => { control.dirty = true; });
      control.node.addEventListener("change", () => { control.dirty = true; });
      controls[name] = control;
      control.node.disabled =
        field.readonly ||
        (record ? field.can_update === false : field.can_create === false) ||
        field.editable === false;
      if (control.node.disabled)
        control.node
          .querySelectorAll("input,select,textarea,button")
          .forEach((node) => (node.disabled = true));
      fieldNodes[name] = label(
        field.label + (field.required ? " *" : ""),
        control.node,
        field.provider_missing ? "Calculated value may be stale: its runtime provider is unavailable." : control.node.disabled ? "Read only" : "",
      );
      if (["INPUT", "SELECT", "TEXTAREA"].includes(control.node.tagName)) control.node.setAttribute("aria-label", field.label + (field.required ? " *" : ""));
      fieldNodes[name].setAttribute("data-vf-field", name);
      for (const type of ["input", "change"]) fieldNodes[name].addEventListener(type, () => clearFieldError(fieldNodes[name]));
    });
    const formFields = el("div");
    if (premium.layout) premium.layout({ descriptor, record, controls, fieldNodes, body, formFields });
    else formFields.append(...Object.values(fieldNodes));
    body.append(formFields);
    if (record) {
      const related = el("div", { class: "vf-related" });
      body.append(related);
      request("related", { id: record.id })
        .then((groups) => {
          if (!ownsDialog()) return;
          groups.forEach((group) => {
            const section = el("section", { class: "vf-designer-row" }, [
              el("h3", { text: `${group.label} · ${group.result.total}` }),
            ]);
            const target = state.objects.find(object => object.slug === group.object);
            const navigate = async (slug, item, fields) => {
              if (!ownsDialog() || !canLeaveRecord()) return;
              closeDialog(true, true);
              const dialogIntent = dialogGeneration;
              let next;
              try { next = await choose(slug); }
              catch (error) { if (dialogIntent === dialogGeneration) throw error; return; }
              if (!next || dialogIntent !== dialogGeneration) return;
              await recordDialog(item, fields, next);
            };
            if (target?.can_create) section.append(button("+ New " + target.singular, safe(() =>
              navigate(group.object, null, {[group.field]: group.multiple ? [record.id] : record.id}))));
            group.result.items.forEach((item) =>
              section.append(button(item.title || "#" + item.id, safe(() => navigate(item.object, item, {})))),
            );
            related.append(section);
          });
        })
        .catch((error) => { if (ownsDialog()) notify(error.message, true); });
      const remove = descriptor.can_delete ? button("Delete record", () => {
          const confirmation = el("p", {
            text: `Delete “${record.title}”? Related-record restrictions still apply.`,
          });
          openDialog(
            "Delete record",
            confirmation,
            mutation(({ request }) => request("delete_record", { id: record.id }), async ({ load }) => {
              await load(); notify("Record deleted.");
            }),
            "Delete record",
          );
        }, false, "delete") : null;
      remove?.classList.add("vf-record-delete");
      body.prepend(el("div", { class: "vf-record-summary" }, [
        el("div", { class: "vf-record-identity" }, [
          el("strong", { class: "vf-record-name", text: record.title || "(Untitled)" }),
          el("span", { class: "vf-record-meta", text: `${state.object.singular} #${record.id}` }),
        ]),
        el("div", { class: "vf-record-actions", role: "group", "aria-label": "Record actions" }, [
          button("History", safe(() => auditDialog(record)), false, "history"),
          remove,
        ]),
      ]));
    }
    const opened = openDialog(
      record ? `${descriptor.can_update ? "Edit" : "View"} ${state.object.singular}` : `New ${state.object.singular}`,
      body,
      (record ? descriptor.can_update : descriptor.can_create) ? mutation(async ({ request }) => {
        const fields = {};
        Object.entries(controls).forEach(([name, control]) => {
          if (!control.node.disabled && control.dirty) fields[name] = control.read();
        });
        return request("save_record", {
          object: object.slug,
          id: record?.id || 0,
          payload: {
            title: title.value,
            status: status.value,
            fields,
            ...(record ? { version: record.version } : {}),
          },
        });
      }, async ({ load }) => { await load(); notify("Record saved."); }) : null,
      "Save", false, true,
    );
    if (!opened) return false;
    presentation = captureDialog();
    return ownsDialog;
  }
  function filtersDialog() {
    if (premium.filters) { premium.filters(); return; }
    const body = el("div");
    const rows = el("div");
    const current = structuredClone(state.query.filters || []);
    const types = state.object.query_types;
    const fields = {
      title: "Title",
      status: "Status",
      ...Object.fromEntries(
        Object.entries(state.object.fields).filter(([name]) => !types || Object.hasOwn(types, name)).map(([name, field]) => [
          name,
          field.label || name,
        ]),
      ),
    };
    const operators = {
      eq: "Equals",
      ne: "Does not equal",
      contains: "Contains",
      starts_with: "Starts with",
      in: "Is one of",
      gt: "Greater than",
      gte: "At least",
      lt: "Less than",
      lte: "At most",
      between: "Between",
      empty: "Is empty",
      not_empty: "Is not empty",
    };
    const add = (filter = {}) => {
      const field = select(fields, filter.field);
      const op = select(operators, filter.operator || "eq");
      const value = input(
        Array.isArray(filter.value)
          ? filter.value.join(",")
          : filter.value ?? "",
      );
      const initialText = value.value;
      const readList = () => Array.isArray(filter.value) && value.value === initialText
        ? filter.value
        : value.value.split(",").map(item => item.trim());
      field.setAttribute("aria-label", "Filter field");
      op.setAttribute("aria-label", "Comparison");
      value.setAttribute("aria-label", "Comparison value");
      const updateValue = () => {
        const type = types?.[field.value];
        for (const option of op.options) {
          option.disabled = type === "list"
            ? !["contains", "empty", "not_empty"].includes(option.value)
            : type === "number" && ["contains", "starts_with"].includes(option.value);
        }
        if (op.selectedOptions[0].disabled) op.value = type === "list" ? "contains" : "eq";
        value.disabled = ["empty", "not_empty"].includes(op.value);
        value.placeholder = value.disabled ? "No value needed" : "Value";
      };
      field.addEventListener("change", updateValue);
      op.addEventListener("change", updateValue);
      updateValue();
      const remove = button("×", () => row.remove());
      remove.setAttribute("aria-label", "Remove filter");
      const row = el("div", { class: "vf-condition" }, [
        field,
        op,
        value,
        remove,
      ]);
      row.read = () => ({
        field: field.value,
        operator: op.value,
        ...(!["empty", "not_empty"].includes(op.value)
          ? {
              value: ["in", "between"].includes(op.value) ? readList() : value.value,
            }
          : {}),
      });
      rows.append(row);
    };
    current.forEach(add);
    body.append(
      el("p", {
        class: "vf-help",
        text: "Records must match every filter. Separate choices or range limits with commas.",
      }),
      rows,
      button("+ Add filter", () => add()),
    );
    openDialog(
      "Filter records",
      body,
      async ({ current }) => {
        const intent = beginTable(current);
        const filters = [...rows.children].map((row) => row.read());
        await loadQuery(intent, { ...state.query, filters, page: 1 });
      },
      "Apply filters",
    );
  }
  function columnsDialog() {
    const rows = el("div");
    const sticky = input("", "checkbox", { checked: state.stickyHeader });
    const known = new Map(state.columns.map(column => [column.field, column]));
    [...state.availableColumns, { field: "id", label: "ID" }, { field: "title", label: "Title" }, { field: "status", label: "Status" }, { field: "version", label: "Version" }, ...Object.entries(state.object.fields).map(([field, definition]) => ({ field, label: definition.label || field }))].forEach(column => { if (!known.has(column.field)) known.set(column.field, column); });
    const selected = new Set(state.columns.map(column => column.field));
    for (const column of known.values()) {
      const visible = input("", "checkbox", { checked: selected.has(column.field), "aria-label": `Show ${column.label}` });
      const width = input(column.width || "", "text", { "aria-label": `Width of ${column.label}`, placeholder: "160px or 20%" });
      const row = el("div", { class: "vf-column-control", "data-column": column.field });
      const up = button("↑", () => {
        if (row.previousElementSibling) rows.insertBefore(row, row.previousElementSibling);
        up.focus();
      });
      up.setAttribute("aria-label", `Move ${column.label} up`);
      const down = button("↓", () => { if (row.nextElementSibling) rows.insertBefore(row.nextElementSibling, row); });
      down.setAttribute("aria-label", `Move ${column.label} down`);
      row.append(label(column.label, visible), width, up, down);
      row.read = () => visible.checked ? { field: column.field, ...(width.value ? { width: width.value } : {}) } : null;
      rows.append(row);
    }
    const body = el("div", {}, [el("p", { class: "vf-help", text: "Choose the columns to show and set their widths. Use the move buttons or drag the column headers to reorder them." }), rows, label("Keep table headers visible while scrolling", sticky)]);
    if (config.configure) body.append(button("Site column defaults", siteColumnsDialog));
    openDialog("Your columns", body, mutation(({ request }) => writePersonalColumns([...rows.children].map(row => row.read()).filter(Boolean), sticky.checked, request), applyPersonalColumns, true));
  }
  function siteColumnsDialog() {
    const choices = {
      id: "ID",
      title: "Title",
      status: "Status",
      version: "Version",
      ...Object.fromEntries(
        Object.entries(state.object.fields).map(([name, field]) => [
          name,
          field.label,
        ]),
      ),
    };
    const body = el("div");
    const rows = el("div");
    const add = (column = {}) => {
      const field = select(choices, column.field || "title");
      const title = input(column.label || "", "text", { "aria-label": "Column label", placeholder: "Label" });
      const width = input(column.width || "", "text", { "aria-label": "Column width", placeholder: "160px or 20%" });
      const remove = button("×", () => row.remove());
      field.setAttribute("aria-label", "Column field");
      remove.setAttribute("aria-label", "Remove column");
      const row = el("div", { class: "vf-condition" }, [field, title, width, remove]);
      row.read = () => ({
        field: field.value,
        ...(title.value ? { label: title.value } : {}),
        ...(width.value ? { width: width.value } : {}),
        ...(column.formatter && field.value === column.field ? { formatter: column.formatter } : {}),
      });
      rows.append(row);
    };
    state.availableColumns.forEach(add);
    body.append(
      el("p", {
        class: "vf-help",
        text: "Columns appear in this order. Optional label and width, such as 160px or 20%.",
      }),
      rows,
      button("+ Add column", () => add()),
    );
    openDialog("Configure columns", body, mutation(({ request }) => request("configure_columns", {
        object: state.object.slug,
        columns: [...rows.children].map((row) => row.read()),
      }), async ({ load }, columns) => { state.availableColumns = state.columns = columns; await load(); }, true));
  }
  async function auditDialog(record) {
    const ownsDialog = beginDialog(), current = captureNavigation();
    const result = await dialogRequest("audit", { id: record.id }, ownsDialog);
    if (!ownsDialog() || !current()) return;
    const rows = Array.isArray(result) ? result : result.items || [];
    const body = el(
      "div",
      {},
      rows.map((item) =>
        el("article", { class: "vf-audit-item" }, [
          el("strong", { text: `${item.event} · ${item.created_at}` }),
          el("pre", {
            text: JSON.stringify(item.after_data ?? item.after ?? {}, null, 2),
          }),
          premium.restore?.(item),
        ]),
      ),
    );
    if (!rows.length)
      body.append(
        el("p", { text: "No history is available for this record." }),
      );
    openDialog("Record history", body, null);
  }
  function download(file) {
    const url = URL.createObjectURL(
      new Blob([file.content], { type: file.mime_type }),
    );
    const anchor = el("a", { href: url, download: file.filename });
    document.body.append(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
  async function indexDialog() {
    const ownsDialog = beginDialog();
    const body = el("div", {}, [
      el("p", {
        class: "vf-help",
        text: "Typed field indexes speed up filters. Record permissions and validation still apply. Configuration changes schedule rebuilds automatically.",
      }),
    ]);
    await Promise.all(
      state.objects.map(async (object) => {
        const status = await dialogRequest("index_status", { object: object.slug }, ownsDialog);
        if (!ownsDialog()) return;
        const feedback = el("p", {
          text: status.complete
            ? "Ready"
            : `Rebuild needed. Last record: ${status.cursor}`,
        });
        const rebuild = button(
          "Rebuild next batch",
          dialogAction(mutation(({ request }) => request("index_rebuild", { object: object.slug }), (_operation, next) => {
            feedback.textContent = next.complete ? "Ready" : `Rebuilding. Last record: ${next.cursor}. Continue with the next batch.`;
          })),
        );
        body.append(
          el("section", { class: "vf-designer-row" }, [
            el("strong", { text: object.label }),
            feedback,
            rebuild,
          ]),
        );
      }),
    );
    if (ownsDialog()) openDialog("Field indexes", body, null);
  }
  async function jobsDialog(operation = null) {
    const ownsDialog = operation ? operation.current : beginDialog();
    const data = operation ? await operation.request("jobs", {}) : await dialogRequest("jobs", {}, ownsDialog);
    if (!ownsDialog()) return false;
    const items = Array.isArray(data) ? data : data.items || [];
    const body = el("div");
    if (!items.length)
      body.append(
        el("p", {
          text: "No background jobs yet. WordPress cron runs queued jobs.",
        }),
      );
    items.forEach((job) =>
      body.append(
        el("article", { class: "vf-designer-row" }, [
          el("strong", { text: `#${job.id} · ${job.kind} · ${job.status}` }),
          el("p", {
            text: `Attempts: ${job.attempts}. Available: ${job.available_at}`,
          }),
          el("p", { text: job.last_error || "" }),
          ["failed", "retry", "blocked"].includes(job.status)
            ? button(
                "Retry",
                dialogAction(mutation(({ request }) => request("retry_job", { id: Number(job.id) }), operation => jobsDialog(operation))),
              )
            : null,
        ]),
      ),
    );
    openDialog("Automation jobs", body, null);
  }
  async function designer(slug = "", template = null) {
    const ownsDialog = beginDialog(!slug);
    const schema = await dialogRequest("schema", {}, ownsDialog);
    if (!ownsDialog()) return;
    const definition = template
      ? { ...template, slug: schema.objects[template.slug] ? "" : template.slug }
      : schema.objects[slug] || {
      slug: "",
      label: "",
      singular: "",
      fields: {},
      access: {},
      automation: [],
      rules: [],
    };
    const editor = window.vfBuildDesigner({
      definition,
      schema,
      roles: config.roles,
    });
    for (const type of ["input", "change"]) editor.element.addEventListener(type, () => editor.element.setAttribute("data-record-dirty", "true"));
    openDialog(
      slug ? "Configure object" : "Create object",
      editor.element,
      mutation(async ({ request }) => {
        const proposed = editor.read();
        await request("save_object", { definition: proposed });
        return proposed;
      }, async (_operation, proposed) => {
        state.object = { slug: proposed.slug };
        return refreshDialog("Object configuration saved.");
      }),
      "Save",
      !slug,
    );
  }
  $("#vf-create-object").addEventListener(
    "click",
    safe(() => designer()),
  );
  const premium = {};
  for (const entry of window.vfWorkspaceExtensions?.actions() || []) Object.assign(premium, entry.factory({ $, el, button, state, notify, request, safe, label, input, select, textValue, openDialog, closeDialog, fieldControl, captureNavigation, navigationAction, captureDialog, captureDialogIntent, captureTable, beginTable, owned, dialogAction, dialogIntent, beginDialog, dialogRequest, mutation, refreshDialog, init, load, loadQuery, download, config }));
  async function configurationExport() { const { request } = owned(captureDialog()); download({ filename: 'vf-configuration.json', content: JSON.stringify(await request('configuration_export'), null, 2), mime_type: 'application/json' }); }
  safe(init)();
})();
