<?php defined( 'ABSPATH' ) || exit; ?>

<div class="wrap makeitso-wrap" x-data="makeitso" x-init="init()">
    <h1 class="makeitso-header">
        <span class="makeitso-logo">MakeItSo</span>
        <span class="makeitso-version">v<?php echo esc_html( MAKEITSO_VERSION ); ?></span>
        <span class="makeitso-recovery-link" title="Bookmark this — use it if the agent breaks your site">
            <a href="<?php echo esc_url( MakeItSo_Recovery::get_recovery_url() ); ?>" onclick="return confirm('This will deactivate all agent-created plugins and rollback the last task. Continue?');">Emergency Recovery</a>
        </span>
    </h1>
    <?php if ( isset( $_GET['makeitso_recovered'] ) ) : // phpcs:ignore ?>
    <div class="notice notice-warning is-dismissible"><p>Emergency recovery executed. Agent-created plugins have been deactivated and the last task was rolled back.</p></div>
    <?php endif; ?>

    <div class="makeitso-layout">

        <!-- Left: Session list -->
        <div class="makeitso-sidebar">
            <button @click="createSession()" class="button button-primary makeitso-new-chat-btn" :disabled="isThinking">
                + New Chat
            </button>

            <div class="makeitso-sessions-list">
                <template x-for="session in sessions" :key="session.id">
                    <div class="makeitso-session-item"
                         :class="{ 'is-active': currentSession && currentSession.id === session.id }"
                         @click="loadSession(session.id)">
                        <span class="makeitso-session-title" x-text="session.title || 'New Chat'"></span>
                        <button class="makeitso-session-delete" @click.stop="archiveSession(session.id)" title="Archive">&times;</button>
                    </div>
                </template>

                <div x-show="sessions.length === 0" class="makeitso-empty-state">
                    No conversations yet. Start a new chat!
                </div>
            </div>
        </div>

        <!-- Center: Chat messages -->
        <div class="makeitso-chat">
            <div class="makeitso-messages" x-ref="messagesContainer">
                <template x-for="msg in messages" :key="msg.id">
                    <div class="makeitso-message" :class="'makeitso-role-' + msg.role">
                        <div class="makeitso-message-role" x-text="msg.role === 'model' ? 'MakeItSo' : (msg.role === 'user' ? 'You' : 'System')"></div>
                        <div class="makeitso-message-content">
                            <!-- Text content -->
                            <div x-show="msg.content" x-html="formatContent(msg.content)"></div>
                            <!-- Tool calls -->
                            <template x-if="msg.tool_calls && msg.tool_calls.length > 0">
                                <div class="makeitso-tool-calls">
                                    <template x-for="tc in msg.tool_calls" :key="tc.id || tc.name">
                                        <div class="makeitso-tool-call">
                                            <span class="makeitso-tool-badge">tool</span>
                                            <span x-text="tc.name"></span>
                                        </div>
                                    </template>
                                </div>
                            </template>
                            <!-- Tool results -->
                            <template x-if="msg.tool_results && msg.tool_results.length > 0">
                                <div class="makeitso-tool-results">
                                    <template x-for="tr in msg.tool_results" :key="tr.id || tr.name">
                                        <details class="makeitso-tool-result">
                                            <summary>
                                                <span class="makeitso-tool-badge makeitso-tool-badge-result">result</span>
                                                <span x-text="tr.name"></span>
                                            </summary>
                                            <pre x-text="JSON.stringify(tr.response, null, 2)"></pre>
                                        </details>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                <div x-show="isThinking" class="makeitso-message makeitso-role-model">
                    <div class="makeitso-message-role">MakeItSo</div>
                    <div class="makeitso-message-content makeitso-thinking">
                        <span class="makeitso-dot"></span>
                        <span class="makeitso-dot"></span>
                        <span class="makeitso-dot"></span>
                    </div>
                </div>

                <div x-show="!currentSession" class="makeitso-empty-state makeitso-chat-empty">
                    Select a conversation or start a new chat.
                </div>
            </div>

            <div class="makeitso-input" x-show="currentSession">
                <textarea
                    x-model="userInput"
                    @keydown.meta.enter="sendMessage()"
                    @keydown.ctrl.enter="sendMessage()"
                    placeholder="Describe what you want to do..."
                    :disabled="isThinking || isRunning"
                    rows="3"></textarea>
                <button @click="sendMessage()"
                        :disabled="!userInput.trim() || isThinking || isRunning"
                        class="button button-primary makeitso-send-btn">
                    Send
                </button>
            </div>
        </div>

        <!-- Right: Task queue -->
        <div class="makeitso-tasks-panel">
            <div class="makeitso-tasks-header">
                <h3>Tasks</h3>
                <button x-show="tasks.length > 0 && hasRunnableTasks()"
                        @click="runAllTasks()"
                        :disabled="isRunning"
                        class="button button-primary button-small">
                    <span x-show="!isRunning">Run All</span>
                    <span x-show="isRunning">Running...</span>
                </button>
            </div>

            <div class="makeitso-tasks-list">
                <template x-for="task in tasks" :key="task.id">
                    <div class="makeitso-task" :class="'makeitso-task-' + task.status">
                        <div class="makeitso-task-header" @click="expandedTask = expandedTask === task.id ? null : task.id">
                            <span class="makeitso-task-status-badge" x-text="task.status"></span>
                            <span class="makeitso-task-desc" x-text="task.description"></span>
                        </div>

                        <div class="makeitso-task-actions">
                            <button x-show="task.status === 'pending'"
                                    @click="runSingleTask(task.id)"
                                    :disabled="isRunning"
                                    class="button button-small">
                                Run
                            </button>
                            <button x-show="task.status === 'failed'"
                                    @click="retryTask(task.id)"
                                    :disabled="isRunning"
                                    class="button button-small">
                                Retry
                            </button>
                            <button x-show="task.status === 'completed'"
                                    @click="rollbackTask(task.id)"
                                    :disabled="isRunning"
                                    class="button button-small makeitso-btn-rollback">
                                Rollback
                            </button>
                            <button x-show="task.status === 'pending'"
                                    @click="cancelTask(task.id)"
                                    :disabled="isRunning"
                                    class="button button-small makeitso-btn-cancel">
                                Cancel
                            </button>
                        </div>

                        <div x-show="expandedTask === task.id" class="makeitso-task-details" x-transition>
                            <template x-if="task.estimated_seconds">
                                <div class="makeitso-task-meta">Est. ~<span x-text="task.estimated_seconds"></span>s</div>
                            </template>
                            <template x-if="task.result">
                                <div class="makeitso-task-result">
                                    <strong>Result:</strong>
                                    <pre x-text="task.result"></pre>
                                </div>
                            </template>
                            <template x-if="task.error">
                                <div class="makeitso-task-error">
                                    <strong>Error:</strong>
                                    <pre x-text="task.error"></pre>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                <div x-show="tasks.length === 0 && currentSession" class="makeitso-empty-state">
                    No tasks yet. Send a message to get started.
                </div>
            </div>
        </div>
    </div>
</div>
