import { answerLabel, controls, correctionChoices, decisionButtons, gameMessage, secondsLeft } from './live-game-state.js';

function node(tag, className, value) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    if (value != null) el.textContent = value;
    return el;
}

function image(url, alt) {
    const img = node('img');
    img.src = url;
    img.alt = alt;
    return img;
}

function replaceOptions(select, options) {
    const old = select.value;
    const previous = [...select.options];
    if (previous.length === options.length && options.every(([value, label], i) =>
        previous[i].value === value && previous[i].textContent === label)) return;
    select.replaceChildren(...options.map(([value, label]) => new Option(label, value)));
    if (options.some(([value]) => value === old)) select.value = old;
}

function scoreTable(title, columns, rows) {
    const wrapper = node('div', 'table-responsive');
    const table = node('table', 'table game-table align-middle mb-0');
    table.createCaption().textContent = title;
    table.caption.className = 'caption-top fw-semibold game-muted';
    const headings = table.createTHead().insertRow();
    for (const column of columns) {
        const heading = node('th', 'small', column);
        heading.scope = 'col';
        headings.append(heading);
    }
    const body = table.createTBody();
    for (const data of rows) {
        const row = body.insertRow();
        for (const value of data) row.insertCell().textContent = value ?? '—';
    }
    wrapper.append(table);
    return wrapper;
}

const sec = (ms) => ms == null ? '—' : (ms / 1000).toFixed(2);
const signed = (value) => value > 0 ? '+' + value : String(value);
const decision = (correct) => correct ? 'Correct' : 'Incorrect';

function statistics(title, items, isPerson) {
    const identity = isPerson ? 'Player' : 'Round';
    const name = (item) => isPerson ? item.name : (item.tiebreaker ? 'Tie ' : 'Q') + item.number;
    const summary = scoreTable(title,
        [identity, isPerson ? 'Proposals' : 'Eligible', 'Attempts', 'Right', 'Wrong', 'Accuracy', 'Avg. buzz', 'Avg. answer'],
        items.map((item) => [
            name(item), isPerson ? item.suggestions : item.eligible, item.attempts, item.correct, item.wrong,
            item.correct_percent == null ? '—' : item.correct_percent + '%', sec(item.avg_buzz_ms), sec(item.avg_answer_ms),
        ]));
    const times = [];
    for (const item of items) {
        for (const [kind, data] of [['Buzz', item.buzz_ms], ['Answer', item.answer_ms]]) {
            if (!data) continue;
            times.push([name(item), kind, sec(data.min), sec(data.median), sec(data.max), data.modes?.map(sec).join(', ') || '—']);
        }
    }
    if (times.length) {
        const details = node('details', 'my-2');
        details.append(node('summary', null, 'Timing details'), scoreTable('Seconds', [identity, 'Time', 'Min', 'Median', 'Max', 'Mode'], times));
        summary.append(details);
    }
    return summary;
}

export function createGameView(panel, host) {
    const find = (selector) => panel.querySelector(selector);
    function text(selector, value, hideEmpty = false) {
        const target = find(selector);
        if (target.textContent !== value) target.textContent = value;
        if (hideEmpty) target.hidden = !value;
    }
    // Round content is frozen. Never replace an in-progress input or download
    // identical media whenever a poll returns fresh, signed media URLs.
    let mediaKey;
    let lastReceipt;
    let entryKey;
    let turnKey;
    let statsKey;
    let standingsKey;
    let reviewKey;
    let corrections = [];
    let suggestionKey;
    const form = find('#answer-form');
    const exact = find('#game-answer');
    const select = find('#game-review');
    const choiceInputs = () => panel.querySelectorAll('input[name="option"]');

    function setAnswer(value) {
        if (!form) return;
        if (exact.disabled) {
            for (const option of choiceInputs()) option.checked = option.value === value;
        } else exact.value = value;
    }

    function renderQuestion(round, play) {
        const question = round?.question;
        find('[data-question-area]').hidden = !question;
        const key = question ? round.id : null;
        if (key !== mediaKey) {
            mediaKey = key;
            lastReceipt = null;
            suggestionKey = null;
            text('[data-question-prompt]', question?.prompt ?? '');
            find('[data-question-images]').replaceChildren(...(question?.images ?? []).map((url, i) => image(url, 'Illustration ' + (i + 1))));
            const options = find('[data-question-options]');
            options.replaceChildren();
            const choice = question?.answer_type === 'multiple_choice';
            if (form) {
                text('[data-saved]', '', true);
                form.reset();
                exact.disabled = choice;
                exact.type = question?.answer_type === 'date' ? 'date' : 'text';
                exact.maxLength = question?.answer_type === 'number' ? 100 : 2000;
                exact.placeholder = question?.answer_type === 'number' ? 'e.g. -3.75 or -3,75' : '';
                find('[data-exact-field]').hidden = choice;
            }
            for (const [i, option] of (question?.options ?? []).entries()) {
                const card = node(form ? 'label' : 'div', 'game-choice');
                if (form) {
                    const radio = node('input');
                    Object.assign(radio, { type: 'radio', name: 'option', value: option.id, required: true });
                    radio.setAttribute('form', form.id);
                    card.append(radio);
                }
                const content = node('div', 'flex-grow-1', answerLabel(question, option.id));
                if (option.image_url) content.append(image(option.image_url, 'Option ' + (i + 1)));
                card.append(content);
                options.append(card);
            }
        }
        if (!question) return;
        const mode = play.mode === 'direct' ? 'Direct answer' :
            play.delivery === 'phone' ? 'Buzzer · Phone entry' : 'Buzzer · Spoken answer';
        text('[data-mode]', mode + (play.scoring === 'first' && play.mode === 'direct' ? ' · First correct wins' : ''));
        const ids = round.answer?.correct_option_ids ?? [];
        const official = round.answer?.exact_answer ?? ids.map((id) => answerLabel(question, id)).join(', ');
        text('[data-question-answer]', round.answer ? 'Correct answer · ' + official : '', true);
        const cards = find('[data-question-options]').children;
        question.options?.forEach((option, i) => cards[i].classList.toggle('correct', ids.includes(option.id)));
        if (form) renderEntry(round, play);
    }

    function renderEntry(round, play) {
        const { attempt, can_submit: submit, can_suggest: suggest, can_buzz: buzz } = play;
        find('[data-action="buzz"]').hidden = !buzz;
        form.hidden = !submit && !suggest;
        form.dataset.action = suggest ? 'suggest' : 'submit';
        for (const radio of choiceInputs()) {
            radio.disabled = form.hidden;
            radio.hidden = form.hidden;
        }
        const editing = submit && attempt?.answer != null;
        text('[data-send]', suggest ? 'Suggest privately' : editing ? 'Update answer' : 'Submit answer');
        text('[data-answer-label]', suggest ? 'Your suggestion' : 'Your answer');
        const help = suggest ? 'Only your captain can submit the official answer.'
            : play.team && play.role !== 'captain' ? 'The first team answer is final.'
            : play.mode === 'buzzer' ? 'Your result stays private until the host releases it.'
            : 'Each change moves your submission to the end of the order.';
        text('#answer-help', help);
        const receipt = [];
        if (attempt) {
            if (attempt.answer != null) {
                receipt.push((play.team ? 'Team answer · ' : 'Submitted · ') + answerLabel(round.question, attempt.answer));
                if (!lastReceipt && editing && !new FormData(form).get(exact.disabled ? 'option' : 'answer')) setAnswer(attempt.answer);
                lastReceipt = attempt.id;
            }
            if (attempt.status === 'queued') receipt.push(play.won ? 'Skipped' : 'Buzz received');
            if (attempt.correct != null) receipt.push(decision(attempt.correct));
            if (attempt.awarded != null) receipt.push(play.tiebreaker ? 'Tie-breaker' : signed(attempt.awarded) + ' points');
            else if (attempt.correct != null) receipt.push('Outside the scoring order');
        }
        text('[data-receipt]', receipt.join(' · '), true);
        const suggestions = play.suggestions ?? [];
        find('[data-suggestions]').hidden = !suggestions.length;
        const key = JSON.stringify([suggestions, submit]);
        if (key !== suggestionKey) {
            suggestionKey = key;
            find('[data-suggestion-list]').replaceChildren(...suggestions.map(({ name, answer }) => {
                const button = node('button', 'btn btn-outline-dark text-break', name + ' · ' + answerLabel(round.question, answer));
                button.type = 'button';
                button.disabled = !submit;
                button.addEventListener('click', () => {
                    setAnswer(answer);
                    find('[data-send]').focus();
                });
                return button;
            }));
        }
    }

    function renderTurn(round, play, next) {
        const turn = find('[data-turn]');
        turn.hidden = !next;
        if (!next) {
            turnKey = null;
            find('[data-turn-actions]').replaceChildren();
            return;
        }
        const key = JSON.stringify([round.state, next, play.host_key]);
        if (turnKey === key) return;
        turnKey = key;
        const label = next.answer_label ?? answerLabel(round.question, next.answer);
        text('[data-turn-name]', (next.status === 'queued' ? 'Next up · ' : 'Current turn · ') + next.name);
        text('[data-turn-answer]', label ? 'Submitted · ' + label : '', true);
        text('[data-host-key]', play.host_key ? 'Private answer key · ' + play.host_key : '', true);
        const buttons = find('[data-turn-actions]');
        buttons.replaceChildren();
        for (const [action, title, correct] of decisionButtons(next, play, round)) {
            const button = node('button', 'btn ' + (buttons.childElementCount ? 'btn-outline-dark' : 'btn-primary'), title);
            button.type = 'button';
            button.dataset.action = action;
            button.dataset.attempt = next.id;
            if (correct != null) button.dataset.correct = String(correct);
            buttons.append(button);
        }
        if (!buttons.childElementCount) {
            buttons.append(node('span', 'game-muted', 'Waiting for a phone answer. After entries close you can ask for a spoken answer.'));
        }
    }

    function renderEntries(round, play, live) {
        const attempts = play.attempts ?? [];
        const buzzer = play.mode === 'buzzer';
        const active = live && buzzer && !play.won && ['open', 'closed'].includes(round?.state);
        renderTurn(round, play, active && attempts.find((attempt) => attempt.status !== 'judged'));
        const key = JSON.stringify([live, round?.id, round?.state, play.won, attempts]);
        if (key === entryKey) return;
        entryKey = key;
        find('[data-attempts]').hidden = !attempts.length;
        text('[data-entries-title]', (buzzer ? 'Buzzer queue' : 'Answer order') + ' · ' + attempts.length);
        find('[data-entries]').replaceChildren(...attempts.map((attempt, i) => {
            const row = node('div', 'game-entry');
            const label = attempt.answer_label ?? answerLabel(round?.question, attempt.answer);
            row.append(node('strong', null, (i + 1) + '. ' + attempt.name));
            if (label) row.append(node('span', null, ' · ' + label));
            const info = [];
            if (buzzer) info.push(({ queued: play.won ? 'Skipped' : 'Waiting', speaking: 'Has the floor', answered: 'Spoken', timeout: 'Timed out', judged: 'Result released' })[attempt.status]);
            if (attempt.correct != null) info.push(decision(attempt.correct));
            if (attempt.awarded != null) info.push(play.tiebreaker ? 'Tie-breaker' : signed(attempt.awarded) + ' points');
            else if (round.state === 'revealed' && attempt.correct != null) info.push('Outside the scoring order');
            row.append(node('div', 'game-muted small', info.join(' · ')));
            return row;
        }));
    }

    function review() {
        const attempt = corrections.find((entry) => entry.id === select.value);
        if (!attempt) return;
        const key = attempt.id + ':' + attempt.correct;
        if (key !== reviewKey) {
            reviewKey = key;
            find('#game-reason').value = '';
        }
        text('[data-review-detail]', [attempt.answer_label ?? attempt.answer, decision(attempt.correct)].filter(Boolean).join(' · '));
        text('[data-correct-button]', attempt.correct ? 'Change to incorrect' : 'Change to correct');
    }
    select?.addEventListener('change', review);

    function hostPanel(snapshot) {
        const { event, round, play, queue } = snapshot;
        const live = event.state === 'live';
        const enabled = controls(snapshot);
        for (const button of panel.querySelectorAll('[data-command]')) button.hidden = !enabled[button.dataset.command];
        const next = find('[data-next-round]');
        next.hidden = !enabled.open;
        replaceOptions(next, (queue ?? []).filter((item) => item.state === 'pending').map((item) => [item.id, 'Question ' + item.number]));
        find('[data-reserve]').hidden = !(live && play.needs_reserve);
        text('[data-host-hint]', enabled.reveal ? 'Reveal publishes the answer to every screen.'
            : play.mode === 'buzzer' && ['open', 'closed'].includes(round?.state)
                ? 'Give the floor to start the clock. Confirm the spoken answer to stop it. Release each result separately.'
                : '', true);
        renderEntries(round, play, live);
        const standings = play.standings ?? [];
        find('[data-rankings]').hidden = !standings.length;
        const board = JSON.stringify(standings);
        if (board !== standingsKey) {
            standingsKey = board;
            find('[data-standings]').replaceChildren(scoreTable('Host view', ['Rank', 'Contestant', 'Points', 'Right', 'Wrong'],
                standings.map(({ rank, name, points, correct, wrong }) => [rank, name, points, correct, wrong])));
        }
        corrections = correctionChoices(snapshot);
        find('[data-corrections]').hidden = !live || !corrections.length;
        replaceOptions(select, corrections.map((item) => [item.id, 'Q' + item.number + ' · ' + item.name + ' · ' + decision(item.correct)]));
        review();
        const stats = play.statistics;
        find('[data-stats]').hidden = !stats;
        const key = JSON.stringify(stats);
        if (stats && key !== statsKey) {
            statsKey = key;
            find('[data-stat-tables]').replaceChildren(
                statistics('Individuals', stats.individuals, true), statistics('Questions', stats.questions, false));
        }
    }

    return {
        render(snapshot) {
            const { event, round, play } = snapshot;
            const role = { host: 'Host', player: 'Player', spectator: 'Spectator', captain: 'Captain', member: 'Team member' }[play.role];
            text('[data-game-state]', [event.state, role].filter(Boolean).join(' · '));
            text('[data-round-number]', !round ? 'Game room' : play.tiebreaker ? 'First-place tie-breaker' : 'Question ' + round.number);
            text('[data-score]', play.score != null ? (play.team ? 'Team' : 'Score') + ' · ' + play.score : '', true);
            text('[data-game-message]', gameMessage(snapshot));
            find('[data-speaking]').hidden = !play.speaker;
            text('[data-speaker]', play.speaker ? 'On the floor · ' + play.speaker : '');
            text('[data-previous-answer]', play.previous_answer ? 'Previous answer · ' + play.previous_answer : '', true);
            text('[data-verdict]', play.verdict ? play.verdict.name + ' · ' + decision(play.verdict.correct) : '', true);
            text('[data-winner]', play.winner ? 'First place · ' + play.winner : '', true);
            renderQuestion(round, play);
            if (host) hostPanel(snapshot);
        },
        tick({ round, play, server_time: time }, elapsed) {
            const question = round?.state === 'open' ? secondsLeft(time, elapsed, round.deadline_at, round.remaining_seconds) : null;
            const speech = play.speaker ? secondsLeft(time, elapsed, play.speech_deadline, play.speech_remaining) : null;
            for (const [selector, seconds] of [['[data-question-timer]', question], ['[data-speaking-timer]', speech]]) {
                text(selector, seconds != null ? seconds + 's' : '');
                find(selector).classList.toggle('urgent', seconds != null && seconds <= 5);
            }
            return (question === 0 && round?.deadline_at) || (speech === 0 && play.speech_deadline);
        },
        readCorrection() {
            const attempt = corrections.find((entry) => entry.id === select.value);
            if (!attempt) return null;
            return { action: 'correct', attempt_id: attempt.id, round_id: attempt.round_id, correct: !attempt.correct, reason: find('#game-reason').value };
        },
        suggested() {
            if (form) text('[data-saved]', 'Your private suggestion was sent to the captain.', true);
        },
        connection(message) { text('[data-game-connection]', message); },
        error(message = '', retry = false) {
            find('[data-error]').hidden = !message;
            text('[data-error-message]', message);
            find('[data-retry]').hidden = !retry;
        },
        lock(busy) {
            for (const button of panel.querySelectorAll('button:not([data-suggestion-list] button)')) button.disabled = busy;
        },
    };
}
