<?php

declare(strict_types=1);

namespace yii\debug\panels\console;

/**
 * Identity and presentation text of the Console panel describing one captured console run.
 */
enum ConsoleMessage: string
{
    /**
     * Caption of the section listing the arguments.
     */
    case ARGUMENTS = 'Arguments';

    /**
     * Label introducing an exception that caused the one listed before it.
     */
    case CAUSED_BY = 'Caused by';

    /**
     * Accessible name of the overview summarizing the console run.
     */
    case CONSOLE_OVERVIEW = 'Console overview';

    /**
     * Label of the processing time.
     */
    case DURATION = 'Duration';

    /**
     * Heading of the section describing the exception that ended the run.
     */
    case EXCEPTION = 'Exception';

    /**
     * Status pill reporting the exit code, formatted with `sprintf()`.
     */
    case EXIT = 'Exit %d';

    /**
     * Label of the exit code on the toolbar.
     */
    case EXIT_CODE = 'Exit code';

    /**
     * Outcome named by the status pill of a run that ended with a non-zero exit code.
     */
    case FAILED = 'Failed';

    /**
     * Label of the controller method or class that handled the run.
     */
    case HANDLER = 'Handler';

    /**
     * Icon key of the panel, shared with the Debug Core icon set.
     */
    case ICON = 'code';

    /**
     * Stable panel and collector ID.
     */
    case ID = 'console';

    /**
     * Heading of the column holding a source location the exception passed through.
     */
    case LOCATION = 'Location';

    /**
     * Method a console capture is stored under in the manifest, shown on the overview pill and the sidebar card.
     */
    case METHOD = 'CONSOLE';

    /**
     * Label of the route or registered name that was run.
     */
    case NAME = 'Name';

    /**
     * History grid value of a capture that is not a console run.
     */
    case NO = 'No';

    /**
     * Heading of the column numbering the source locations of the exception.
     */
    case NUMBER = '#';

    /**
     * Caption of the section listing the options.
     */
    case OPTIONS = 'Options';

    /**
     * Label of the peak memory.
     */
    case PEAK_MEMORY = 'Peak memory';

    /**
     * Title of the disclosure listing the source locations the exception passed through.
     */
    case STACK_TRACE = 'Stack trace';

    /**
     * Outcome named by the status pill of a run that ended with exit code `0`.
     */
    case SUCCEEDED = 'Succeeded';

    /**
     * Label of the time of day the run started.
     */
    case TIME = 'Time';

    /**
     * Panel title used in the debugger navigation, and heading of the History column marking console runs.
     */
    case TITLE = 'Console';

    /**
     * Value shown for a field the capture did not record.
     */
    case UNAVAILABLE = 'Unavailable';

    /**
     * Label of the operating-system user the run executed as.
     */
    case USER = 'User';

    /**
     * Label of the directory the run executed in.
     */
    case WORKING_DIRECTORY = 'Working directory';

    /**
     * History grid value of a console run.
     */
    case YES = 'Yes';
}
