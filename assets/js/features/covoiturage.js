export function initCovoiturage(signal) {
  const find = (id) => document.getElementById(id);
  const date = find('date');
  const dialog = find('dialog');
  const form = find('form');
  const sampleDay = '2026-11-20';
  const teachers = [
    {
      name: 'Vous',
      blocks: [
        [8, 10],
        [14, 16],
      ],
    },
    {
      name: 'Camille Martin',
      blocks: [
        [8, 12],
        [14, 16],
      ],
    },
    {
      name: 'Thomas Meyer',
      blocks: [
        [10, 12],
        [14, 18],
      ],
    },
    {
      name: 'Sophie Weber',
      blocks: [
        [8.5, 12],
        [14, 16.5],
      ],
    },
    {
      name: 'Nadia Klein',
      blocks: [
        [8, 11],
        [13, 17],
      ],
    },
    {
      name: 'Julien Fischer',
      blocks: [
        [9, 11],
        [13, 16],
      ],
    },
    {
      name: 'Léa Schneider',
      blocks: [
        [8, 10],
        [14, 15],
      ],
    },
    {
      name: 'Malik Benali',
      blocks: [
        [9.5, 12],
        [15, 17.5],
      ],
    },
    {
      name: 'Élise Laurent',
      blocks: [
        [10, 12],
        [14, 16.5],
      ],
    },
    {
      name: 'Hugo Bernard',
      blocks: [
        [8.25, 11],
        [14, 15.75],
      ],
    },
    {
      name: 'Amina Diallo',
      blocks: [
        [9, 12],
        [14, 18],
      ],
    },
    {
      name: 'Inès Schmitt',
      blocks: [
        [8, 12],
        [15, 18],
      ],
    },
  ];
  const schedules = {
    '2026-11-18': [
      {
        name: 'Vous',
        blocks: [
          [9, 12],
          [14, 17],
        ],
      },
      {
        name: 'Sophie Weber',
        blocks: [
          [9, 12],
          [15, 17.5],
        ],
      },
    ],
    '2026-11-19': [
      {
        name: 'Vous',
        blocks: [
          [8, 10],
          [16, 18],
        ],
      },
      {
        name: 'Thomas Meyer',
        blocks: [
          [10, 12],
          [14, 17],
        ],
      },
      {
        name: 'Sophie Weber',
        blocks: [
          [8.5, 12],
          [14, 17.5],
        ],
      },
    ],
    [sampleDay]: teachers,
  };
  const storageKey = 'unishare-demo-v1';
  let state = { rides: [], settings: {} };
  try {
    state = { ...state, ...JSON.parse(localStorage.getItem(storageKey) || '{}') };
  } catch {}
  const dateKey = (value) =>
    [
      value.getFullYear(),
      String(value.getMonth() + 1).padStart(2, '0'),
      String(value.getDate()).padStart(2, '0'),
    ].join('-');
  const todayKey = () => dateKey(new Date());
  if (date) date.value = todayKey();

  function isTravelDay(day) {
    if (!day) return false;
    const weekday = new Date(day + 'T12:00:00').getDay();
    return day >= todayKey() && ((weekday >= 1 && weekday <= 5) || Boolean(schedules[day]));
  }
  const readable = (value) =>
    new Date(value + 'T12:00:00').toLocaleDateString('fr-FR', {
      weekday: 'long',
      day: 'numeric',
      month: 'long',
    });
  const weekFormat = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' });
  const weekButtonFormat = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' });
  function weekDays(anchor) {
    const monday = new Date(anchor + 'T12:00:00');
    monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7));
    return Array.from({ length: 7 }, (_, index) => {
      const day = new Date(monday);
      day.setDate(monday.getDate() + index);
      return day;
    });
  }
  const formatWeek = (days) => weekFormat.formatRange(days[0], days.at(-1)).replaceAll('\u2013', '-');
  const clock = (value) => value.replace(':', ' h ');
  const sampleRides = [
    { id: 'sample', day: sampleDay, name: 'Camille Martin', out: '07:15', back: '16:15', seats: 2 },
    { id: 'sample-sophie-20', day: sampleDay, name: 'Sophie Weber', out: '07:30', back: '16:40', seats: 3 },
    { id: 'sample-nadia', day: sampleDay, name: 'Nadia Klein', out: '07:20', back: '17:15', seats: 1 },
    { id: 'sample-julien', day: sampleDay, name: 'Julien Fischer', out: '07:30', back: '16:20', seats: 2 },
    { id: 'sample-lea', day: sampleDay, name: 'Léa Schneider', out: '07:10', back: '16:10', seats: 3 },
    { id: 'sample-malik', day: sampleDay, name: 'Malik Benali', out: '07:25', back: '17:45', seats: 4 },
    { id: 'sample-hugo', day: sampleDay, name: 'Hugo Bernard', out: '07:25', back: '16:10', seats: 1 },
    { id: 'sample-amina', day: sampleDay, name: 'Amina Diallo', out: '07:30', back: '18:10', seats: 2 },
    { id: 'sample-sophie', day: '2026-11-19', name: 'Sophie Weber', out: '07:30', back: '18:10', seats: 2 },
    { id: 'sample-thomas', day: '2026-11-19', name: 'Thomas Meyer', out: '07:30', back: '18:15', seats: 2 },
  ];
  state.bookedRideIds ??= state.booked ? ['sample'] : [];
  delete state.booked;
  const proposedRideOn = (day) => state.rides.find((ride) => ride.day === day);
  const reservedRideOn = (day) =>
    sampleRides.find((ride) => ride.day === day && state.bookedRideIds.includes(ride.id));
  function proposalBlockReason(day) {
    if (!isTravelDay(day)) return 'La date de ce trajet n’est plus disponible.';
    if (proposedRideOn(day)) return 'Vous avez déjà proposé une voiture ce jour.';
    if (reservedRideOn(day)) return 'Quittez votre réservation pour proposer une voiture ce jour.';
    return '';
  }
  function save(message) {
    try {
      localStorage.setItem(storageKey, JSON.stringify(state));
    } catch {}
    render();
    find('status').textContent = message;
  }
  function move(days) {
    const value = new Date((date.value || todayKey()) + 'T12:00:00');
    value.setDate(value.getDate() + days);
    date.value = dateKey(value);
    render();
  }
  function seatMap(available, booked) {
    const remaining = available - Number(booked);
    const count =
      remaining > 1 ? remaining + ' places libres' : remaining === 1 ? '1 place libre' : 'Complet';
    const seats = Array.from({ length: available + 1 }, (_, index) => {
      const occupied = index === 0 || (index === 1 && booked);
      return `<span class="car-seat${occupied ? ' occupied' : ''}">${occupied ? '<span class="interface-icon" aria-hidden="true"><span class="us us-user"></span><span class="icon-fallback">●</span></span>' : ''}</span>`;
    }).join('');
    return `<figure class="ride-capacity">
      <div class="car-top" aria-hidden="true"><div class="car-cabin">${seats}</div></div>
      <figcaption>${count}</figcaption>
    </figure>`;
  }
  function rideCard(ride, personalView, recommendedId) {
    const own = ride.name === 'Vous';
    const booked = state.bookedRideIds.includes(ride.id);
    const recommended = ride.id === recommendedId;
    const score = rideScore(ride);
    const replacing =
      !booked && sampleRides.some((item) => item.day === ride.day && state.bookedRideIds.includes(item.id));
    const action = own
      ? 'Supprimer le trajet'
      : booked
        ? 'Quitter le trajet'
        : replacing
          ? 'Choisir à la place'
          : 'Rejoindre';
    const reservationBlocked = !own && !booked && Boolean(proposedRideOn(ride.day));
    const actionButton = `<button class="${own || booked || reservationBlocked ? 'outline' : 'primary'}"
      type="button" data-ride="${ride.id}"${reservationBlocked ? ' disabled' : ''}>
      ${reservationBlocked ? 'Trajet indisponible' : action}
    </button>`;
    const detailButton = `<button class="${personalView ? 'primary' : 'text-button'}" type="button" data-detail="${ride.id}">Détails</button>`;
    const dateAndStatus = personalView
      ? `<div class="my-ride-meta">
          <p class="my-ride-date">${readable(ride.day)}</p>
          <span class="my-ride-state${booked ? ' is-booked' : ''}">
            ${booked ? 'Passager · Place réservée' : 'Conducteur · Voiture proposée'}
          </span>
        </div>`
      : '';
    return `<article class="ride${recommended ? ' recommended-ride' : ''}">
      ${dateAndStatus}
      <div class="ride-overview">
        <div>
          ${personalView ? `<h4>${ride.name}</h4>` : `<h3>${ride.name}</h3>`}
          ${score === undefined ? '' : `<p class="ride-score"><strong>${score} % compatible</strong></p>`}
          ${recommended ? '<p class="ride-recommendation"><span class="interface-icon" aria-hidden="true"><span class="us us-check"></span><span class="icon-fallback">✓</span></span> Trajet recommandé</p>' : ''}
          <dl class="ride-times">
            <div><dt>Aller · Rotonde</dt><dd>${clock(ride.out)}</dd></div>
            <div><dt>Retour · IUT</dt><dd>${clock(ride.back)}</dd></div>
          </dl>
        </div>
        ${seatMap(ride.seats, booked)}
      </div>
      ${booked && !personalView ? '<p class="booking-note">Votre place est réservée.</p>' : ''}
      <div class="ride-actions">
        ${personalView ? detailButton + actionButton : actionButton + detailButton}
      </div></article>`;
  }
  const times = (blocks) => [blocks[0][0], blocks.at(-1)[1]];
  const gapMinutes = (first, second) => Math.round(Math.abs(first - second) * 60);
  const compatibilityScore = (morning, evening) => Math.max(0, Math.round(100 - (morning + evening) / 4));

  function rideScore(ride) {
    const group = schedules[ride.day];
    const teacher = group?.slice(1).find((person) => person.name === ride.name);
    if (!teacher) return undefined;
    const [ownStart, ownEnd] = times(group[0].blocks);
    const [start, end] = times(teacher.blocks);
    return compatibilityScore(gapMinutes(start, ownStart), gapMinutes(end, ownEnd));
  }
  const clockHour = (value) => {
    const minutes = Math.round(value * 60);
    return (
      Math.floor(minutes / 60) + ' h' + (minutes % 60 ? ' ' + String(minutes % 60).padStart(2, '0') : '')
    );
  };
  function timeline(day, weekday, group, bookedRide, recommendedRide) {
    const [ownStart, ownEnd] = times(group[0].blocks);
    const spans = group.map((teacher) => times(teacher.blocks));
    const firstHour = Math.floor(Math.min(...spans.map(([start]) => start)));
    const lastHour = Math.ceil(Math.max(...spans.map(([, end]) => end)));
    const position = (hour) => ((hour - firstHour) / (lastHour - firstHour)) * 100;
    const hatchId = 'wait-hatch-' + day;
    const bar = (kind, start, end, y, height, fill = '') => `<rect class="${kind}" x="${position(start)}%"
      y="${y}" width="${position(end) - position(start)}%" height="${height}" ${fill}></rect>`;
    const minutes = (value) => clockHour(value / 60).replace(/^0 h (\d+)$/, '$1 min');

    const [ownRow, ...otherRows] = group.map(({ name }, index) => {
      const [start, end] = spans[index];
      const morning = gapMinutes(start, ownStart);
      const evening = gapMinutes(end, ownEnd);
      const score = compatibilityScore(morning, evening);
      const wait = (label, who, duration) =>
        '<li><strong>' + label + '</strong> · ' + who + ' ' + minutes(duration) + '</li>';
      const firstName = name.split(' ')[0];
      const notes = [
        index && morning
          ? wait('Aller', start > ownStart ? firstName + ' attend' : 'Vous attendez', morning)
          : '',
        index && evening
          ? wait('Retour', end < ownEnd ? firstName + ' attend' : 'Vous attendez', evening)
          : '',
      ].join('');
      const delays = notes
        ? [
            morning
              ? bar(
                  'presence-delay',
                  Math.min(start, ownStart),
                  Math.max(start, ownStart),
                  27,
                  11,
                  'fill="url(#' + hatchId + ')"',
                )
              : '',
            evening
              ? bar(
                  'presence-delay',
                  Math.min(end, ownEnd),
                  Math.max(end, ownEnd),
                  27,
                  11,
                  'fill="url(#' + hatchId + ')"',
                )
              : '',
          ].join('')
        : '';
      const comparison = index
        ? '<span class="presence-score"><strong>' + score + ' %</strong> compatible</span>'
        : '';
      const waiting = index
        ? notes
          ? '<ul class="presence-wait">' + notes + '</ul>'
          : '<p class="presence-wait">Aucun écart horaire</p>'
        : '';

      const inCrew = bookedRide && (index === 0 || name === bookedRide.name);
      const crewLabel = index === 0 ? 'Avec ' + bookedRide?.name : 'Votre conducteur';
      const crew = inCrew
        ? '<span class="presence-crew"><span class="interface-icon" aria-hidden="true"><span class="us us-check"></span><span class="icon-fallback">✓</span></span> ' +
          crewLabel +
          '</span>'
        : '';

      const recommended = name === recommendedRide?.name;
      const recommendation = recommended
        ? '<span class="presence-recommendation"><span class="interface-icon" aria-hidden="true"><span class="us us-check"></span><span class="icon-fallback">✓</span></span> Trajet recommandé</span>'
        : '';

      const markup =
        '<li class="presence-row' +
        (inCrew ? ' in-crew' : '') +
        (recommended ? ' recommended-presence' : '') +
        '"><div class="presence-heading"><strong>' +
        name +
        '</strong>' +
        '<span class="presence-hours">' +
        clockHour(start) +
        ' - ' +
        clockHour(end) +
        '</span></div>' +
        crew +
        recommendation +
        '<svg class="presence-track" aria-hidden="true">' +
        (index === 0
          ? `<defs><pattern id="${hatchId}" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(-45)">
            <rect class="presence-hatch-ground" width="6" height="6"></rect>
            <rect class="presence-hatch-line" width="2" height="6"></rect>
          </pattern></defs>`
          : '') +
        bar('presence-span', start, end, 0, 27) +
        delays +
        '</svg>' +
        (index ? '<div class="presence-comparison">' + comparison + waiting + '</div>' : '') +
        '</li>';
      return { score, name, markup };
    });
    otherRows.sort((left, right) => right.score - left.score || left.name.localeCompare(right.name, 'fr'));
    const rows = otherRows.map((row) => row.markup).join('');
    const hasWaiting = spans.some(([start, end]) => start !== ownStart || end !== ownEnd);
    const legend = hasWaiting
      ? '<p class="presence-key"><i class="presence-delay" aria-hidden="true"></i> Attente si covoiturage</p>'
      : '';
    const axis =
      '<div class="presence-axis" aria-hidden="true"><span>' +
      clockHour(firstHour) +
      '</span><span>' +
      clockHour((firstHour + lastHour) / 2) +
      '</span><span>' +
      clockHour(lastHour) +
      '</span></div>';
    return (
      '<section class="presence-cards weekday-' +
      weekday +
      '"><div class="presence-sticky"><h3 class="week-day-title">' +
      readable(day) +
      '</h3>' +
      legend +
      '<section class="presence-card presence-self" aria-label="Votre présence">' +
      axis +
      '<ul class="presence-rows">' +
      ownRow.markup +
      '</ul></section></div>' +
      (rows
        ? '<section class="presence-card presence-colleagues" aria-label="Collègues à Haguenau">' +
          '<ul class="presence-rows">' +
          rows +
          '</ul></section>'
        : '') +
      '</section>'
    );
  }
  function showRide(ride) {
    const own = ride.name === 'Vous';
    const [hours, minutes] = ride.out.split(':').map(Number);
    const arrival = ((hours * 60 + minutes + 30) % 1440) / 60;
    const passengers = state.bookedRideIds.includes(ride.id) ? 'Vous' : 'Aucun passager inscrit.';
    find('ride-detail-body').innerHTML =
      '<h2 id="ride-detail-title">' +
      (own ? 'Votre voiture' : 'Voiture de ' + ride.name) +
      '</h2><p class="muted">' +
      readable(ride.day) +
      '</p><p>Départ de Rotonde · <strong>' +
      clock(ride.out) +
      '</strong><br>Arrivée estimée à l’IUT · <strong>' +
      clockHour(arrival) +
      '</strong><br>Retour de l’IUT · <strong>' +
      clock(ride.back) +
      '</strong></p><h3>Équipage</h3><p>' +
      passengers +
      '</p><p class="muted">En rejoignant ce trajet, vous acceptez les horaires de l’équipage.</p>';
    find('ride-detail').showModal();
  }
  function render() {
    if (date) renderCalendar();
    const trips = find('mine');
    if (trips) {
      const today = todayKey();
      const mine = [...sampleRides.filter((ride) => state.bookedRideIds.includes(ride.id)), ...state.rides]
        .filter((ride) => ride.day >= today)
        .sort((left, right) => left.day.localeCompare(right.day) || left.out.localeCompare(right.out));
      const weeks = new Map();
      for (const ride of mine) {
        const week = formatWeek(weekDays(ride.day));
        if (!weeks.has(week)) weeks.set(week, []);
        weeks.get(week).push(rideCard(ride, true));
      }
      trips.innerHTML = [...weeks]
        .map(([week, cards]) => `<section class="my-rides-week"><h3>${week}</h3>${cards.join('')}</section>`)
        .join('');
      find('empty-trips').hidden = mine.length > 0;
    }
  }

  function renderCalendar() {
    const selected = date.value || todayKey();
    const days = weekDays(selected);
    find('selected-date').textContent = formatWeek(days);
    const anchor = new Date(selected + 'T12:00:00');
    const firstOfMonth = new Date(anchor.getFullYear(), anchor.getMonth(), 1, 12);
    const weekButtons = [];
    for (let first = firstOfMonth; first.getMonth() === anchor.getMonth(); ) {
      const week = weekDays(dateKey(first));
      const isSelected = dateKey(week[0]) === dateKey(days[0]);
      weekButtons.push(
        '<button type="button" class="week-tone-' +
          (weekButtons.length + 1) +
          '" data-day="' +
          dateKey(first) +
          '" aria-pressed="' +
          isSelected +
          '">' +
          weekButtonFormat.formatRange(week[0], week.at(-1)).replaceAll('\u2013', '-') +
          '</button>',
      );
      first = new Date(week.at(-1));
      first.setDate(first.getDate() + 1);
    }
    find('demo-dates').innerHTML = weekButtons.join('');

    const rideScroll = new Map(
      [...find('rides').querySelectorAll('[data-ride-day]')].map((list) => [
        list.dataset.rideDay,
        list.scrollLeft,
      ]),
    );
    const weeklyRides = [];
    const weeklyPresence = [];
    for (const value of days) {
      const day = dateKey(value);
      if (!isTravelDay(day)) continue;
      const weekday = value.getDay();
      const rides = [...sampleRides, ...state.rides]
        .filter((ride) => ride.day === day)
        .sort(
          (left, right) =>
            (rideScore(right) ?? -1) - (rideScore(left) ?? -1) ||
            left.out.localeCompare(right.out) ||
            left.name.localeCompare(right.name, 'fr'),
        );
      const proposed = proposedRideOn(day);
      const recommended = proposed ? undefined : rides.find((ride) => rideScore(ride) !== undefined);
      const booked = reservedRideOn(day);
      const cards = rides.map((ride) => rideCard(ride, false, recommended?.id)).join('');
      const dayAction = proposed
        ? '<p class="ride-day-notice">Votre voiture couvre déjà l’aller et le retour.</p>'
        : booked
          ? '<p class="ride-day-notice">Votre réservation couvre l’aller et le retour. Vous pouvez changer d’équipage.</p>'
          : `<button class="outline" data-propose="${day}" type="button">
              <span class="interface-icon" aria-hidden="true">
                <span class="us us-plus"></span><span class="icon-fallback">+</span>
              </span>
              Proposer une voiture
            </button>`;
      weeklyRides.push(
        '<section class="ride-day weekday-' +
          weekday +
          '"><h3 class="week-day-title">' +
          readable(day) +
          '</h3>' +
          (cards
            ? '<div class="ride-day-list" tabindex="0" role="region" aria-label="Trajets du ' +
              readable(day) +
              '" data-ride-day="' +
              day +
              '">' +
              cards +
              '</div>'
            : '<p class="empty">Aucun covoiturage proposé.</p>') +
          dayAction +
          '</section>',
      );
      if (schedules[day]) weeklyPresence.push(timeline(day, weekday, schedules[day], booked, recommended));
    }
    find('rides').innerHTML =
      weeklyRides.join('') || '<p class="empty">Aucun jour à venir cette semaine.</p>';
    find('rides')
      .querySelectorAll('[data-ride-day]')
      .forEach((list) => {
        list.scrollLeft = rideScroll.get(list.dataset.rideDay) ?? 0;
      });
    find('presence').innerHTML =
      weeklyPresence.join('') || '<p class="empty">Aucune présence planifiée cette semaine.</p>';
  }
  find('app').addEventListener('click', (event) => {
    const quick = event.target.closest('button[data-day]');
    if (quick) {
      date.value = quick.dataset.day;
      render();
      find('demo-dates').querySelector('[aria-pressed=true]')?.focus();
      return;
    }
    const detail = event.target.closest('button[data-detail]');
    if (detail) {
      const ride = [...sampleRides, ...state.rides].find((item) => item.id === detail.dataset.detail);
      if (ride) showRide(ride);
      return;
    }
    const button = event.target.closest('button[data-ride]');
    if (!button) return;
    const id = button.dataset.ride;
    const offeredRide = sampleRides.find((ride) => ride.id === id);
    if (offeredRide) {
      if (state.bookedRideIds.includes(id)) {
        state.bookedRideIds = state.bookedRideIds.filter((rideId) => rideId !== id);
        save('Votre réservation a été annulée.');
      } else {
        if (!isTravelDay(offeredRide.day) || proposedRideOn(offeredRide.day)) {
          find('status').textContent = 'Impossible de réserver un autre aller-retour pour cette journée.';
          return;
        }
        state.bookedRideIds = state.bookedRideIds.filter(
          (rideId) => !sampleRides.some((ride) => ride.id === rideId && ride.day === offeredRide.day),
        );
        state.bookedRideIds.push(id);
        save('Votre place est réservée pour le trajet de ' + offeredRide.name + '.');
      }
    } else {
      state.rides = state.rides.filter((ride) => ride.id !== id);
      save('Votre trajet a été supprimé.');
    }
  });
  if (date) {
    find('prev').onclick = () => move(-7);
    find('next').onclick = () => move(7);
    find('today').onclick = () => {
      date.value = dateKey(new Date());
      render();
    };
    date.onchange = render;
    let proposedDay;
    find('rides').addEventListener('click', (event) => {
      const button = event.target.closest('[data-propose]');
      if (!button) return;
      const day = button.dataset.propose;
      const blockReason = proposalBlockReason(day);
      if (blockReason) {
        find('status').textContent = blockReason;
        return;
      }
      proposedDay = day;
      form.reset();
      form.elements.back.setCustomValidity('');
      find('propose-date').textContent = readable(proposedDay);
      dialog.showModal();
    });
    form.elements.back.oninput = () => form.elements.back.setCustomValidity('');
    find('cancel').onclick = () => dialog.close();
    form.onsubmit = (event) => {
      event.preventDefault();
      const fields = new FormData(form);
      const blockReason = proposalBlockReason(proposedDay);
      if (blockReason) {
        dialog.close();
        find('status').textContent = blockReason;
        return;
      }
      if (fields.get('back') <= fields.get('out')) {
        form.elements.back.setCustomValidity('Le retour doit être après le départ.');
        form.elements.back.reportValidity();
        return;
      }
      state.rides.push({
        id: globalThis.crypto?.randomUUID?.() ?? String(Date.now()),
        day: proposedDay,
        name: 'Vous',
        out: fields.get('out'),
        back: fields.get('back'),
        seats: Number(fields.get('seats')),
      });
      dialog.close();
      save('Votre trajet a été ajouté.');
    };
  }
  const preferences = state.settings || {};
  function showAdeStatus() {
    find('ade-status').textContent = state.settings?.feed
      ? 'Synchronisation simulée · 3 journées de démonstration'
      : 'ADE à configurer';
  }
  if (find('settings')) {
    showAdeStatus();
    find('feed').value = preferences.feed || '';
    find('email').checked = preferences.email ?? true;
    find('push').checked = preferences.push ?? false;
    find('sample-feed').onclick = () => {
      find('feed').value = 'https://example.org/calendrier-ade.ics';
      find('status').textContent = 'Le lien du planning fictif est prêt à enregistrer.';
    };
    find('settings').onsubmit = (event) => {
      event.preventDefault();
      state.settings = { feed: find('feed').value, email: find('email').checked, push: find('push').checked };
      showAdeStatus();
      save('Préférences enregistrées sur cet appareil.');
    };
  }
  render();

  const dateOptions = find('date-options');
  if (dateOptions) {
    const desktopWeekSelector = matchMedia('(min-width: 741px)');
    function syncWeekSelector() {
      dateOptions.open = desktopWeekSelector.matches;
    }
    desktopWeekSelector.addEventListener('change', syncWeekSelector, { signal });
    syncWeekSelector();
  }
}
