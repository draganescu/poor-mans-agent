/**
 * MakeItSo Admin UI — Alpine.js component.
 *
 * Registered via alpine:init so it's available before Alpine starts.
 */
document.addEventListener('alpine:init', function () {
    Alpine.data('makeitso', function () {
        return {
        sessions: [],
        currentSession: null,
        messages: [],
        tasks: [],
        userInput: '',
        isThinking: false,
        isRunning: false,
        expandedTask: null,

        async init() {
            await this.loadSessions();
        },

        // -------------------------------------------------------------------------
        // API Helper
        // -------------------------------------------------------------------------

        async api(endpoint, method, body) {
            method = method || 'GET';
            const opts = {
                method: method,
                headers: {
                    'X-WP-Nonce': makeitsoConfig.nonce,
                    'Content-Type': 'application/json',
                },
            };
            if (body) {
                opts.body = JSON.stringify(body);
            }
            const res = await fetch(makeitsoConfig.restUrl + endpoint, opts);
            if (!res.ok) {
                const text = await res.text();
                throw new Error(text || 'Request failed');
            }
            return res.json();
        },

        // -------------------------------------------------------------------------
        // Sessions
        // -------------------------------------------------------------------------

        async loadSessions() {
            this.sessions = await this.api('sessions');
        },

        async createSession() {
            const session = await this.api('sessions', 'POST', { title: '' });
            this.sessions.unshift(session);
            await this.loadSession(session.id);
        },

        async loadSession(sessionId) {
            this.currentSession = await this.api('sessions/' + sessionId);
            this.messages = await this.api('sessions/' + sessionId + '/messages');
            this.tasks = await this.api('sessions/' + sessionId + '/tasks');
            this.$nextTick(() => this.scrollToBottom());
        },

        async archiveSession(sessionId) {
            await this.api('sessions/' + sessionId, 'DELETE');
            this.sessions = this.sessions.filter(s => s.id !== sessionId);
            if (this.currentSession && this.currentSession.id === sessionId) {
                this.currentSession = null;
                this.messages = [];
                this.tasks = [];
            }
        },

        // -------------------------------------------------------------------------
        // Messages
        // -------------------------------------------------------------------------

        async sendMessage() {
            const text = this.userInput.trim();
            if (!text || !this.currentSession) return;

            this.userInput = '';
            this.isThinking = true;

            // Optimistic: show user message immediately.
            this.messages.push({
                id: 'temp-' + Date.now(),
                role: 'user',
                content: text,
                tool_calls: null,
                tool_results: null,
            });
            this.scrollToBottom();

            try {
                const response = await this.api(
                    'sessions/' + this.currentSession.id + '/messages',
                    'POST',
                    { content: text }
                );

                // Replace temp message.
                this.messages.pop();
                this.messages.push(response.user_message);

                if (response.model_message) {
                    this.messages.push(response.model_message);
                }

                // Update tasks.
                if (response.tasks && response.tasks.length > 0) {
                    this.tasks = await this.api('sessions/' + this.currentSession.id + '/tasks');
                }

                // Update session list (title may have changed).
                await this.loadSessions();

                // Auto-run tasks after decomposition.
                if (this.tasks.length > 0 && this.hasRunnableTasks()) {
                    this.isThinking = false;
                    this.scrollToBottom();
                    await this.runAllTasks();
                    return;
                }

            } catch (err) {
                this.messages.push({
                    id: 'error-' + Date.now(),
                    role: 'system',
                    content: 'Error: ' + err.message,
                    tool_calls: null,
                    tool_results: null,
                });
            }

            this.isThinking = false;
            this.scrollToBottom();
        },

        // -------------------------------------------------------------------------
        // Tasks
        // -------------------------------------------------------------------------

        hasRunnableTasks() {
            return this.tasks.some(t => t.status === 'pending' || t.status === 'running');
        },

        async runSingleTask(taskId) {
            this.isRunning = true;
            try {
                await this.executeTask(taskId);
            } catch (err) {
                console.error('Task execution error:', err);
            }
            this.isRunning = false;
        },

        async runAllTasks() {
            this.isRunning = true;
            try {
                let hasMore = true;
                while (hasMore) {
                    const result = await this.api(
                        'sessions/' + this.currentSession.id + '/run-all',
                        'POST'
                    );

                    this.handleTaskResult(result);

                    if (result.status === 'needs_continuation') {
                        // Continue the same task.
                        continue;
                    } else if (result.next_task_id) {
                        // Move to next task — the run-all endpoint will pick it up.
                        continue;
                    } else {
                        hasMore = false;
                    }
                }
            } catch (err) {
                console.error('Run all error:', err);
            }
            this.isRunning = false;
        },

        async executeTask(taskId) {
            const result = await this.api('tasks/' + taskId + '/run', 'POST');
            this.handleTaskResult(result);

            // If needs continuation, keep going.
            if (result.status === 'needs_continuation') {
                await this.executeTask(taskId);
            }
        },

        handleTaskResult(result) {
            // Update task in list.
            if (result.task) {
                const idx = this.tasks.findIndex(t => t.id === result.task.id);
                if (idx >= 0) {
                    this.tasks[idx] = result.task;
                } else {
                    this.tasks.push(result.task);
                }
                // Force reactivity.
                this.tasks = [...this.tasks];
            }

            // Add new messages.
            if (result.new_messages && result.new_messages.length > 0) {
                for (const msg of result.new_messages) {
                    // Avoid duplicates.
                    if (!this.messages.find(m => m.id === msg.id)) {
                        this.messages.push(msg);
                    }
                }
                this.scrollToBottom();
            }

            // If redecomposed, reload tasks.
            if (result.status === 'redecomposed' && this.currentSession) {
                this.api('sessions/' + this.currentSession.id + '/tasks').then(tasks => {
                    this.tasks = tasks;
                });
            }
        },

        async retryTask(taskId) {
            this.isRunning = true;
            try {
                const result = await this.api('tasks/' + taskId + '/retry', 'POST');
                this.handleTaskResult(result);

                if (result.status === 'needs_continuation') {
                    await this.executeTask(taskId);
                }
            } catch (err) {
                console.error('Retry error:', err);
            }
            this.isRunning = false;
        },

        async cancelTask(taskId) {
            await this.api('tasks/' + taskId + '/cancel', 'POST');
            const idx = this.tasks.findIndex(t => t.id === taskId);
            if (idx >= 0) {
                this.tasks[idx].status = 'cancelled';
                this.tasks = [...this.tasks];
            }
        },

        async rollbackTask(taskId) {
            if (!confirm('Rollback all changes made by this task?')) return;

            this.isRunning = true;
            try {
                const result = await this.api('tasks/' + taskId + '/rollback', 'POST');
                this.messages.push({
                    id: 'rollback-' + Date.now(),
                    role: 'system',
                    content: 'Rolled back task. Operations: ' + JSON.stringify(result.operations),
                    tool_calls: null,
                    tool_results: null,
                });
                this.scrollToBottom();
            } catch (err) {
                console.error('Rollback error:', err);
            }
            this.isRunning = false;
        },

        // -------------------------------------------------------------------------
        // Helpers
        // -------------------------------------------------------------------------

        formatContent(content) {
            if (!content) return '';
            // Basic markdown-ish formatting: escape HTML, convert newlines, code blocks.
            let html = this.escapeHtml(content);
            // Code blocks.
            html = html.replace(/```(\w*)\n([\s\S]*?)```/g, '<pre class="makeitso-code"><code>$2</code></pre>');
            // Inline code.
            html = html.replace(/`([^`]+)`/g, '<code class="makeitso-inline-code">$1</code>');
            // Bold.
            html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
            // Newlines to <br>.
            html = html.replace(/\n/g, '<br>');
            return html;
        },

        escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        },

        scrollToBottom() {
            this.$nextTick(() => {
                const container = this.$refs.messagesContainer;
                if (container) {
                    container.scrollTop = container.scrollHeight;
                }
            });
        },
        };
    });
});
