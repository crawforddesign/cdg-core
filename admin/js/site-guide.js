/* CDG Core — Site guide dashboard widget: search + category filter. */
(function () {
  function init(root) {
    var limit = parseInt(root.getAttribute("data-limit"), 10) || 5;
    var search = root.querySelector("[data-search]");
    var chips = root.querySelectorAll("[data-cat]");
    var select = root.querySelector("[data-cat-select]");
    var rows = root.querySelectorAll("[data-doc]");
    var pinned = root.querySelector("[data-pinned]");
    var heading = root.querySelector("[data-list-heading]");
    var count = root.querySelector("[data-result-count]");
    var none = root.querySelector("[data-no-results]");
    var noneTitle = root.querySelector("[data-no-results-title]");
    var tiles = root.querySelector("[data-tiles]");
    var searchOnly = root.querySelector("[data-search-only]");
    var cat = "";
    var t = null;

    function hasCat(el) { return !cat || (" " + el.getAttribute("data-cats") + " ").indexOf(" " + cat + " ") !== -1; }

    function apply() {
      var q = search ? search.value.trim().toLowerCase() : "";
      var max = q || cat ? 50 : limit;
      var matches = 0;
      rows.forEach(function (li) {
        var ok = hasCat(li) && (!q || li.getAttribute("data-text").indexOf(q) !== -1);
        if (ok) matches++;
        li.hidden = !ok || matches > max;
      });
      // Compact style: the tiles give way to a result list while searching.
      if (tiles) { tiles.hidden = !!q; }
      if (searchOnly) { searchOnly.hidden = !q; }
      if (pinned) { pinned.hidden = !!q || !hasCat(pinned); }
      if (heading) {
        heading.textContent = q ? heading.getAttribute("data-search")
          : (cat ? (root.querySelector('[data-cat="' + cat + '"]') || {}).firstChild.textContent.trim() : heading.getAttribute("data-default"));
      }
      if (count) {
        count.textContent = q ? (matches === 1 ? count.getAttribute("data-one") : count.getAttribute("data-many").replace("%d", matches)) : "";
      }
      var empty = (q || cat) && matches === 0;
      if (none) {
        none.hidden = !empty || (!q && !!tiles);
        if (noneTitle && q) noneTitle.textContent = noneTitle.getAttribute("data-template").replace("%s", search.value.trim());
      }
    }

    function setCat(value) {
      cat = value;
      chips.forEach(function (c) { c.setAttribute("aria-pressed", c.getAttribute("data-cat") === cat ? "true" : "false"); });
      if (select) select.value = cat;
      apply();
    }

    chips.forEach(function (c) { c.addEventListener("click", function () { setCat(c.getAttribute("data-cat")); }); });
    if (select) select.addEventListener("change", function () { setCat(select.value); });
    if (search) {
      search.addEventListener("input", function () { clearTimeout(t); t = setTimeout(apply, 80); });
      search.addEventListener("keydown", function (e) {
        // Enter opens the first match instead of submitting anything.
        if (e.key === "Enter") {
          e.preventDefault();
          var first = Array.prototype.find.call(rows, function (li) { return !li.hidden; });
          if (first && search.value.trim()) first.querySelector("a").click();
        } else if (e.key === "Escape" && search.value) {
          search.value = ""; apply();
        }
      });
    }
    root.querySelectorAll("[data-reset]").forEach(function (b) {
      b.addEventListener("click", function () { if (search) search.value = ""; setCat(""); if (search) search.focus(); });
    });
  }

  function boot() { document.querySelectorAll("[data-cdg-sg]").forEach(init); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot); else boot();
})();
