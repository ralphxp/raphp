//! File dialogs (plan P3.12b, `docs/protocol/dialogs.md`): what PHP asks for, what it is told back, and the table
//! of the dialogs that are open.
//!
//! A dialog is asked for with `dialog.open` and answered with exactly one `dialog.result` event, whatever ends it:
//! the user choosing or cancelling, PHP closing it (`dialog.close`) or answering it (`dialog.simulate`), or the
//! portal failing. Who reports is whoever takes the dialog out of the [`DialogTable`] first, so the answer is
//! never sent twice and never lost.
//!
//! The headless backend keeps a dialog open until PHP answers it with `dialog.simulate`; the window backend asks
//! the desktop's FileChooser portal on a thread of the dialog's own (`portal.rs`), so the UI thread never waits.

use std::collections::BTreeMap;
use std::sync::{Mutex, MutexGuard, PoisonError};

use serde_json::{Value, json};

use crate::events::{Event, MAX_EVENT_BYTES};

/// How many dialogs may be open at once (my number: an application has one or two).
pub(crate) const MAX_OPEN_DIALOGS: usize = 16;
pub(crate) const MAX_FILTERS: usize = 64;
pub(crate) const MAX_PATTERNS: usize = 64;
/// A filter name or pattern.
pub(crate) const MAX_FILTER_TEXT: usize = 256;
pub(crate) const MAX_TITLE: usize = 1024;
/// A folder, a suggested file name or a simulated path (Linux's PATH_MAX).
pub(crate) const MAX_PATH: usize = 4096;
/// The paths of one simulated answer.
pub(crate) const MAX_SIMULATED_PATHS: usize = 1024;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum DialogKind {
    OpenFile,
    SaveFile,
    OpenFolder,
}

impl DialogKind {
    pub fn parse(text: &str) -> Option<Self> {
        match text {
            "open_file" => Some(Self::OpenFile),
            "save_file" => Some(Self::SaveFile),
            "open_folder" => Some(Self::OpenFolder),
            _ => None,
        }
    }
}

/// A named set of glob patterns (`*.txt`) the user can pick in the dialog.
#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) struct DialogFilter {
    pub name: String,
    pub patterns: Vec<String>,
}

/// What `dialog.open` asked for, checked.
#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) struct DialogRequest {
    pub kind: DialogKind,
    /// Empty: the portal's own title.
    pub title: String,
    /// Several files or folders may be chosen (not for `save_file`).
    pub multiple: bool,
    /// Not for `open_folder`.
    pub filters: Vec<DialogFilter>,
    /// An absolute path the dialog starts in.
    pub folder: Option<String>,
    /// The file name a save dialog suggests (only for `save_file`).
    pub name: Option<String>,
}

/// How a dialog ended.
#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) enum DialogOutcome {
    /// Absolute paths, at least one.
    Chosen(Vec<String>),
    /// The user cancelled, or PHP closed the dialog.
    Cancelled,
    /// The dialog could not be shown or did not end normally. The text is for people.
    Failed(String),
}

/// Reads a `dialog.open` command's fields after `id` and `window`. The error is the message of a `bad_field`.
pub(crate) fn parse_request(
    kind: &str,
    title: Option<String>,
    multiple: Option<bool>,
    filters: Option<&Value>,
    folder: Option<String>,
    name: Option<String>,
) -> Result<DialogRequest, String> {
    let kind = DialogKind::parse(kind).ok_or_else(|| {
        format!(
            "\"kind\" must be \"open_file\", \"save_file\" or \"open_folder\", not \"{}\"",
            kind.chars().take(64).collect::<String>()
        )
    })?;

    if multiple.is_some() && kind == DialogKind::SaveFile {
        return Err("\"multiple\" is not for a save_file dialog".to_owned());
    }
    if name.is_some() && kind != DialogKind::SaveFile {
        return Err("\"name\" is only for a save_file dialog".to_owned());
    }
    if filters.is_some() && kind == DialogKind::OpenFolder {
        return Err("\"filters\" are not for an open_folder dialog".to_owned());
    }
    if let Some(folder) = &folder
        && (!folder.starts_with('/') || folder.contains('\0'))
    {
        return Err("\"folder\" must be an absolute path".to_owned());
    }
    if let Some(name) = &name
        && (name.is_empty() || name.contains('/') || name.contains('\0'))
    {
        return Err("\"name\" must be a file name, without a \"/\"".to_owned());
    }

    Ok(DialogRequest {
        kind,
        title: title.unwrap_or_default(),
        multiple: multiple.unwrap_or(false),
        filters: match filters {
            None | Some(Value::Null) => Vec::new(),
            Some(value) => parse_filters(value)?,
        },
        folder,
        name,
    })
}

fn parse_filters(value: &Value) -> Result<Vec<DialogFilter>, String> {
    let Value::Array(items) = value else {
        return Err("\"filters\" must be an array".to_owned());
    };
    if items.len() > MAX_FILTERS {
        return Err(format!("at most {MAX_FILTERS} filters"));
    }

    items
        .iter()
        .enumerate()
        .map(|(index, item)| {
            let Value::Object(map) = item else {
                return Err(format!("filters[{index}] must be an object"));
            };
            if let Some(other) = map.keys().find(|key| *key != "name" && *key != "patterns") {
                return Err(format!(
                    "filters[{index}] has a field \"{}\" a filter does not have",
                    other.chars().take(64).collect::<String>()
                ));
            }
            let name = match map.get("name") {
                Some(Value::String(name)) if !name.is_empty() && name.len() <= MAX_FILTER_TEXT => {
                    name.clone()
                }
                _ => {
                    return Err(format!(
                        "filters[{index}] needs a \"name\" of 1 to {MAX_FILTER_TEXT} bytes"
                    ));
                }
            };
            let Some(Value::Array(patterns)) = map.get("patterns") else {
                return Err(format!("filters[{index}] needs a \"patterns\" array"));
            };
            if patterns.is_empty() || patterns.len() > MAX_PATTERNS {
                return Err(format!(
                    "filters[{index}] needs 1 to {MAX_PATTERNS} patterns"
                ));
            }
            let patterns = patterns
                .iter()
                .map(|pattern| match pattern {
                    Value::String(text)
                        if !text.is_empty()
                            && text.len() <= MAX_FILTER_TEXT
                            && !text.contains('\0') =>
                    {
                        Ok(text.clone())
                    }
                    _ => Err(format!(
                        "filters[{index}]: a pattern is a string of 1 to {MAX_FILTER_TEXT} bytes"
                    )),
                })
                .collect::<Result<Vec<_>, _>>()?;

            Ok(DialogFilter { name, patterns })
        })
        .collect()
}

/// Reads a `dialog.simulate` answer. The error is the message of a `bad_field`.
pub(crate) fn parse_outcome(
    outcome: &str,
    paths: Option<&Value>,
    message: Option<String>,
) -> Result<DialogOutcome, String> {
    match outcome {
        "chosen" => {
            if message.is_some() {
                return Err("\"message\" is only for a failed outcome".to_owned());
            }
            let Some(Value::Array(items)) = paths else {
                return Err("a chosen outcome needs a \"paths\" array".to_owned());
            };
            if items.is_empty() || items.len() > MAX_SIMULATED_PATHS {
                return Err(format!(
                    "a chosen outcome needs 1 to {MAX_SIMULATED_PATHS} paths"
                ));
            }
            items
                .iter()
                .map(|item| match item {
                    Value::String(path)
                        if path.starts_with('/')
                            && path.len() <= MAX_PATH
                            && !path.contains('\0') =>
                    {
                        Ok(path.clone())
                    }
                    _ => Err("a path is an absolute path of at most 4096 bytes".to_owned()),
                })
                .collect::<Result<Vec<_>, _>>()
                .map(DialogOutcome::Chosen)
        }
        "cancelled" | "failed" if paths.is_some() => {
            Err("\"paths\" are only for a chosen outcome".to_owned())
        }
        "cancelled" if message.is_some() => {
            Err("\"message\" is only for a failed outcome".to_owned())
        }
        "cancelled" => Ok(DialogOutcome::Cancelled),
        "failed" => Ok(DialogOutcome::Failed(
            message.unwrap_or_else(|| "simulated".to_owned()),
        )),
        other => Err(format!(
            "\"outcome\" must be \"chosen\", \"cancelled\" or \"failed\", not \"{}\"",
            other.chars().take(64).collect::<String>()
        )),
    }
}

/// The one event that answers a dialog. An answer too large for one event (a great many files chosen) is
/// reported as a failure instead, so that PHP still hears that the dialog ended.
pub(crate) fn result_event(id: u64, outcome: &DialogOutcome) -> Event {
    let body = match outcome {
        DialogOutcome::Chosen(paths) => {
            json!({"type": "dialog.result", "dialog": id, "outcome": "chosen", "paths": paths})
        }
        DialogOutcome::Cancelled => {
            json!({"type": "dialog.result", "dialog": id, "outcome": "cancelled", "paths": []})
        }
        DialogOutcome::Failed(message) => json!({
            "type": "dialog.result", "dialog": id, "outcome": "failed", "paths": [],
            "message": message.chars().take(1024).collect::<String>(),
        }),
    };
    let text = body.to_string();

    if text.len() >= MAX_EVENT_BYTES {
        let DialogOutcome::Chosen(paths) = outcome else {
            unreachable!("only a list of paths can be this long");
        };
        return result_event(
            id,
            &DialogOutcome::Failed(format!(
                "{} paths were chosen, too many for one event of at most {} bytes",
                paths.len(),
                MAX_EVENT_BYTES
            )),
        );
    }

    Event::discrete(text)
}

/// The dialogs that are open, each with what ends it early (for a portal dialog: the sender that stops its thread).
/// Shared between the UI thread and the dialogs' threads.
pub(crate) struct DialogTable<T> {
    open: Mutex<BTreeMap<u64, T>>,
}

impl<T> Default for DialogTable<T> {
    fn default() -> Self {
        Self {
            open: Mutex::new(BTreeMap::new()),
        }
    }
}

impl<T> DialogTable<T> {
    /// Adds a dialog, unless as many as allowed are open already.
    pub fn insert(&self, id: u64, value: T) -> Result<(), String> {
        let mut open = self.lock();
        if open.len() >= MAX_OPEN_DIALOGS {
            return Err(format!("at most {MAX_OPEN_DIALOGS} dialogs open at once"));
        }
        open.insert(id, value);

        Ok(())
    }

    /// Takes the dialog out. Whoever gets `Some` is the one who reports its result.
    pub fn finish(&self, id: u64) -> Option<T> {
        self.lock().remove(&id)
    }

    /// Takes every dialog out, reporting none (the UI is ending).
    pub fn finish_all(&self) -> Vec<T> {
        std::mem::take(&mut *self.lock()).into_values().collect()
    }

    pub fn is_open(&self, id: u64) -> bool {
        self.lock().contains_key(&id)
    }

    pub fn len(&self) -> usize {
        self.lock().len()
    }

    fn lock(&self) -> MutexGuard<'_, BTreeMap<u64, T>> {
        self.open.lock().unwrap_or_else(PoisonError::into_inner)
    }
}
