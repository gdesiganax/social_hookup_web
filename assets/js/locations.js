// Dependent country / state / LGA selects (see location_picker_html()).
(function () {
  var source = document.getElementById('location-catalog');
  if (!source) { return; }
  var countries = (JSON.parse(source.textContent) || {}).countries || [];

  function option(value, label, selected) {
    var el = document.createElement('option');
    el.value = value;
    el.textContent = label;
    if (selected) { el.selected = true; }
    return el;
  }

  function findCountry(code) {
    for (var i = 0; i < countries.length; i++) { if (countries[i].code === code) { return countries[i]; } }
    return countries[0];
  }

  document.querySelectorAll('[data-location-picker]').forEach(function (picker) {
    var broad = picker.getAttribute('data-allow-broad') === '1';
    var countrySelect = picker.querySelector('[data-location-country]');
    var regionSelect = picker.querySelector('[data-location-region]');
    var localitySelect = picker.querySelector('[data-location-locality]');

    function fillLocalities() {
      var country = findCountry(countrySelect.value);
      var region = null;
      country.regions.forEach(function (r) { if (r.name === regionSelect.value) { region = r; } });
      localitySelect.innerHTML = '';
      if (!region) {
        localitySelect.appendChild(option('', 'Choose a ' + country.region_label.toLowerCase() + ' first'));
        localitySelect.disabled = true;
        return;
      }
      localitySelect.disabled = false;
      localitySelect.appendChild(option('', 'All of ' + region.name));
      region.localities.forEach(function (name) { localitySelect.appendChild(option(name, name)); });
    }

    function fillRegions() {
      var country = findCountry(countrySelect.value);
      picker.querySelector('[data-region-label]').textContent = country.region_label;
      picker.querySelector('[data-locality-label]').textContent = country.locality_label + ' (optional)';
      regionSelect.innerHTML = '';
      regionSelect.appendChild(option('', broad ? 'All of ' + country.name : 'Choose ' + country.region_label.toLowerCase()));
      country.regions.forEach(function (r) { regionSelect.appendChild(option(r.name, r.name)); });
      fillLocalities();
    }

    countrySelect.addEventListener('change', fillRegions);
    regionSelect.addEventListener('change', fillLocalities);
  });

  // Post composer: show the location picker only for "Location" posts.
  document.querySelectorAll('[data-audience-form]').forEach(function (form) {
    var box = form.querySelector('[data-audience-location]');
    function sync() {
      var checked = form.querySelector('input[name="audience"]:checked');
      var location = checked && checked.value === 'location';
      box.classList.toggle('d-none', !location);
      box.querySelectorAll('select').forEach(function (s) {
        s.disabled = !location || (s.hasAttribute('data-location-locality') && s.options.length <= 1);
      });
    }
    form.querySelectorAll('input[name="audience"]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  });
})();
