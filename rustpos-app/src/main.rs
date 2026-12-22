use std::process::ExitCode;

// mimalloc handles a server's many small, short-lived allocations across threads faster than the system allocator...
#[global_allocator]
static GLOBAL: mimalloc::MiMalloc = mimalloc::MiMalloc;

fn main() -> ExitCode {
    let arguments = std::env::args_os()
        .skip(1)
        .map(|argument| argument.to_string_lossy().into_owned());

    if let Some(reason) = app::support::schema_guard::refusal(arguments) {
        eprintln!("{reason}");
        return ExitCode::FAILURE;
    }

    app::configure().run()
}
