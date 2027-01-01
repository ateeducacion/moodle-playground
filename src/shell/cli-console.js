const MAX_SUGGESTIONS = 6;
const ACCESS_LABELS = {
  read: "",
  write: "changes the site",
  blocked: "not available here",
};
const $ = (selector) => document.querySelector(selector);

/**
 * The console for moosh and the scripts of admin/cli: a dock below the site
 * (ADR-0057). It mirrors src/shell/occ-console.js of
 * ateeducacion/nextcloud-playground.
 *
 * Commands and their output stay in this module's memory. They can contain
 * passwords, so they never go to the runtime log, Sentry or browser storage.
 *
 * - `postToRemote(message)` sends a message towards the PHP worker.
 * - `reloadSite()` reloads the page of the site and tells whether it could.
 */
export function initCliConsole({ postToRemote, reloadSite }) {
  const els = {
    toggle: $("#console-toggle-button"),
    dock: $("#console"),
    clear: $("#console-clear"),
    expand: $("#console-expand"),
    close: $("#console-close"),
    output: $("#console-output"),
    empty: $("#console-empty"),
    suggestions: $("#console-suggestions"),
    input: $("#console-input"),
    run: $("#console-run"),
  };
  const phone = window.matchMedia("(max-width: 720px)");

  let ready = false;
  let refocus = false;
  // [{ name, description, access }] of this site, or null until it is asked.
  let commands = null;
  // { id, entry } of the command that waits for its result.
  let running = null;
  // Newest first; -1 is the line being typed.
  const history = [];
  let historyIndex = -1;
  let draft = "";
  let matches = [];
  let selected = 0;

  update();

  els.toggle.addEventListener("click", toggle);
  els.close.addEventListener("click", close);
  els.clear.addEventListener("click", clear);
  els.expand.addEventListener("click", () => {
    const tall = els.dock.classList.toggle("is-tall");
    els.expand.textContent = tall ? "Shrink" : "Expand";
  });
  els.run.addEventListener("click", () => submit(els.input.value));
  els.input.addEventListener("input", () => {
    historyIndex = -1;
    suggest();
  });
  els.input.addEventListener("keydown", onKeyDown);
  els.input.addEventListener("blur", hideSuggestions);
  // Keep the focus in the input, so that a click is not a blur first.
  els.suggestions.addEventListener("mousedown", (event) =>
    event.preventDefault(),
  );
  document.addEventListener("keydown", (event) => {
    const backtick = event.key === "`" || event.code === "Backquote";
    if (backtick && event.ctrlKey && !event.altKey && !event.metaKey) {
      event.preventDefault();
      toggle();
    }
  });

  return { closeOnPhone, handleMessage, setReady };

  /** The site can answer commands, or it (re)starts and cannot any more. */
  function setReady(value) {
    if (!value && running) {
      postToRemote({ kind: "cancel-command", id: running.id });
      finish({
        stderr:
          "The Playground restarted before this command finished. Its changes may be lost.",
        exitCode: null,
      });
    }
    if (ready && !value) {
      refocus = document.activeElement === els.input;
    }
    ready = value;
    if (!ready) {
      commands = null;
    }
    loadCommands();
    update();
    if (ready && refocus) {
      refocus = false;
      els.input.focus();
    }
  }

  // moosh lists its own commands, which needs its download and one run: only
  // for a console that is in use.
  function loadCommands() {
    if (ready && !commands && !els.dock.hidden) {
      commands = [];
      postToRemote({ kind: "list-commands" });
    }
  }

  /** On phones the console covers the side panel. Tells whether it did. */
  function closeOnPhone() {
    const covers = phone.matches && !els.dock.hidden;
    if (covers) {
      close();
    }
    return covers;
  }

  function handleMessage(message) {
    if (message.kind === "command-list") {
      commands = message.commands;
      if (document.activeElement === els.input) {
        suggest();
      }
    } else if (running && message.id === running.id) {
      finish(message);
    }
  }

  function toggle() {
    if (els.dock.hidden) {
      els.dock.hidden = false;
      els.toggle.setAttribute("aria-expanded", "true");
      loadCommands();
      els.input.focus();
    } else {
      close();
    }
  }

  function close() {
    const hadFocus = els.dock.contains(document.activeElement);
    els.dock.hidden = true;
    els.toggle.setAttribute("aria-expanded", "false");
    if (hadFocus) {
      els.toggle.focus();
    }
  }

  function clear() {
    els.output.replaceChildren(
      els.empty,
      ...(running ? [running.entry.root] : []),
    );
    els.empty.hidden = Boolean(running);
  }

  // Enable the controls for the current state.
  function update() {
    const canPress = ready && !running;
    // A disabled button would drop the focus.
    if (document.activeElement === els.run && !canPress) {
      els.input.focus();
    }
    els.input.disabled = !ready;
    els.input.readOnly = Boolean(running);
    els.input.placeholder = ready ? "course:list" : "Waiting for the site…";
    els.run.disabled = !canPress;
    els.run.textContent = running ? "Running…" : "Run";
  }

  function submit(line) {
    const command = line.trim();
    if (!command || !ready || running) {
      return;
    }
    if (history[0] !== command) {
      history.unshift(command);
    }
    historyIndex = -1;
    els.input.value = "";
    hideSuggestions();

    running = {
      id: globalThis.crypto.randomUUID(),
      entry: addEntry(command),
    };
    update();
    if (!postToRemote({ kind: "run-command", id: running.id, command })) {
      finish({ stderr: "The site is not available.", exitCode: null });
    }
  }

  function finish(result) {
    const { entry } = running;
    running = null;
    showResult(entry, result, Boolean(result.changed && reloadSite()));
    update();
  }

  function addEntry(command) {
    const root = createElement("div", "console__entry");
    const head = createElement("div", "console__entry-head");
    const status = createElement("span", "console__status", "running…");
    const again = createElement("button", "console__again", "Run again");
    again.type = "button";
    again.hidden = true;
    again.addEventListener("click", () => submit(command));
    const body = createElement("div", "console__entry-body");
    head.append(createElement("span", "console__command", command), status);
    head.append(again);
    root.append(head, body);
    els.empty.hidden = true;
    els.output.append(root);
    scrollToEnd();
    return { root, status, again, body };
  }

  function showResult({ root, status, again, body }, result, reloaded) {
    const { stdout, stderr, exitCode, blocked, durationMs = 0 } = result;
    // A command can also write to stderr on success: only the exit code tells.
    root.classList.toggle("is-error", exitCode !== 0 && !blocked);
    root.classList.toggle("is-blocked", Boolean(blocked));
    if (blocked) {
      status.textContent = "not run";
    } else if (exitCode === null) {
      status.textContent = "failed";
    } else {
      status.textContent = `exit ${exitCode}, ${(durationMs / 1000).toFixed(1)} s`;
    }

    again.hidden = false;
    body.replaceChildren();
    const messages = trimLines(stderr);
    const output = trimLines(stdout);
    if (messages) {
      body.append(createElement("div", "console__messages", messages));
    }
    if (output) {
      const pre = createElement("pre", "console__stdout", output);
      // Scrollable with the keyboard too.
      pre.tabIndex = 0;
      body.append(pre);
    }
    if (reloaded) {
      body.append(
        createElement("div", "console__note", "The page above was reloaded."),
      );
    }
    scrollToEnd();
  }

  function scrollToEnd() {
    els.output.scrollTop = els.output.scrollHeight;
  }

  function onKeyDown(event) {
    if (event.isComposing || running) {
      return;
    }
    const open = matches.length > 0;
    if (event.key === "Enter") {
      event.preventDefault();
      submit(els.input.value);
    } else if (event.key === "Tab" && !event.shiftKey && open) {
      event.preventDefault();
      complete(matches[selected].name);
    } else if (event.key === "Escape" && open) {
      event.preventDefault();
      hideSuggestions();
    } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      const step = event.key === "ArrowDown" ? 1 : -1;
      if (open) {
        select((selected + step + matches.length) % matches.length);
      } else {
        showHistory(historyIndex - step);
      }
    }
  }

  // Without a command there, the line stays as it is.
  function showHistory(index) {
    if (index < -1 || index >= history.length) {
      return;
    }
    if (historyIndex === -1) {
      draft = els.input.value;
    }
    historyIndex = index;
    els.input.value = history[index] ?? draft;
  }

  function suggest() {
    const text = els.input.value;
    const query = text.trim();
    matches =
      query && !/\s/u.test(text)
        ? (commands || [])
            .filter(({ name }) => name.includes(query) && name !== query)
            .slice(0, MAX_SUGGESTIONS)
        : [];
    els.suggestions.replaceChildren(
      ...matches.map((command, index) => {
        const option = createElement("button", "console__suggestion");
        option.type = "button";
        option.id = `console-suggestion-${index}`;
        option.tabIndex = -1;
        option.dataset.access = command.access;
        option.setAttribute("role", "option");
        option.append(
          createElement("span", "console__suggestion-name", command.name),
          createElement(
            "span",
            "console__suggestion-text",
            command.description,
          ),
          createElement(
            "span",
            "console__suggestion-tag",
            ACCESS_LABELS[command.access],
          ),
        );
        option.addEventListener("click", () => complete(command.name));
        return option;
      }),
    );
    els.suggestions.hidden = matches.length === 0;
    els.input.setAttribute("aria-expanded", String(matches.length > 0));
    if (matches.length > 0) {
      select(0);
    } else {
      els.input.removeAttribute("aria-activedescendant");
    }
  }

  function hideSuggestions() {
    matches = [];
    els.suggestions.hidden = true;
    els.input.setAttribute("aria-expanded", "false");
    els.input.removeAttribute("aria-activedescendant");
  }

  function select(index) {
    selected = index;
    [...els.suggestions.children].forEach((option, i) => {
      option.setAttribute("aria-selected", String(i === index));
    });
    els.input.setAttribute(
      "aria-activedescendant",
      `console-suggestion-${index}`,
    );
  }

  function complete(name) {
    els.input.value = `${name} `;
    hideSuggestions();
    els.input.focus();
  }
}

function createElement(tag, className, text = "") {
  const element = document.createElement(tag);
  element.className = className;
  element.textContent = text;
  return element;
}

// Drop the empty lines around a table, but keep the spaces that align it.
function trimLines(text = "") {
  return text.replace(/^(?:[ \t]*\r?\n)+/u, "").trimEnd();
}
