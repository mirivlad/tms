const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const baseURL = process.env.APP_URL || 'http://127.0.0.1:18080';
const username = process.env.UIUX_TEST_USER || 'uiuxadmin';
const password = process.env.UIUX_TEST_PASSWORD;
assert.ok(password, 'Set UIUX_TEST_PASSWORD for a dedicated test user');

(async () => {
    const browser = await chromium.launch({headless: true, executablePath: process.env.UIUX_CHROMIUM_PATH || undefined});
    try {
        const page = await browser.newPage({baseURL, viewport: {width: 1278, height: 900}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto('/login');
        await page.locator('input[name=username]').fill(username);
        await page.locator('input[name=password]').fill(password);
        await Promise.all([page.waitForURL(/\/dashboard/), page.locator('form').filter({has: page.locator('input[name=password]')}).locator('button[type=submit]').click()]);
        const csrf = await page.locator('input[name=_csrf]').first().getAttribute('value');
        assert.ok(csrf);
        const suffix = Date.now().toString();
        const projectName = 'UIUX project ' + suffix;
        const projectCreate = await page.request.post('/projects', {form: {_csrf: csrf, name: projectName, description: 'UIUX isolated test', lifecycle_status:'active'}, maxRedirects:0});
        assert.equal(projectCreate.status(), 302);
        await page.goto('/tasks?project=all');
        const projectId = await page.locator('select[name=project] option').filter({hasText: projectName}).getAttribute('value');
        assert.ok(projectId);
        const create = async (title, form={}) => {
            const response = await page.request.post('/tasks/quick-add', {headers:{Accept:'application/json'}, form:{_csrf:csrf,title,...form}});
            assert.equal(response.status(),201,await response.text());
            return (await response.json()).task_id;
        };
        const taskTitle = 'UIUX upcoming ' + suffix;
        const looseTitle = 'UIUX without deadline ' + suffix;
        const overdueTitle = 'UIUX overdue ' + suffix;
        const taskId = await create(taskTitle,{project_id:projectId,deadline:'2099-01-15T12:00',description:'Long unbroken content ' + 'x'.repeat(500)});
        const looseId = await create(looseTitle);
        const overdueId = await create(overdueTitle,{deadline:'2000-01-01T12:00'});
        const itemResponse = await page.request.post('/tasks/'+taskId+'/checklist', {form:{_csrf:csrf,text:'UIUX checklist entry'},maxRedirects:0});
        assert.equal(itemResponse.status(),302);
        const itemResponse2 = await page.request.post('/tasks/'+taskId+'/checklist', {form:{_csrf:csrf,text:'Another entry'},maxRedirects:0});
        assert.equal(itemResponse2.status(),302);
        const layoutTitle = 'UIUX card layout ' + suffix;
        const layoutId = await create(layoutTitle,{project_id:projectId,description:'Short description for the card layout scenario'});
        const layoutChecklist = await page.request.post('/tasks/'+layoutId+'/checklist', {form:{_csrf:csrf,text:'Layout checklist item'},maxRedirects:0});
        assert.equal(layoutChecklist.status(),302);
        const layoutAttachment = await page.request.post('/tasks/'+layoutId+'/attachments', {
            multipart:{
                _csrf:csrf,
                'attachments[]':{
                    name:'layout-attachment-with-a-very-long-file-name-for-wrapping-check.txt',
                    mimeType:'text/plain',
                    buffer:Buffer.from('card layout attachment\n'),
                },
            },
            maxRedirects:0,
        });
        assert.equal(layoutAttachment.status(),302);
        const longLayoutUrl = 'https://example.com/' + 'layout-segment-'.repeat(24) + 'end';
        const longLayoutComment = '<p>' + 'Long layout discussion text that must not stretch the task columns. '.repeat(35) + '</p>'
            + '<p><a href="' + longLayoutUrl + '">' + longLayoutUrl + '</a></p>'
            + '<p>' + 'x'.repeat(500) + '</p>';
        const layoutComment = await page.request.post('/tasks/'+layoutId+'/discussion', {
            form:{_csrf:csrf,return_to:'/tasks/'+layoutId,body:longLayoutComment},
            maxRedirects:0,
        });
        assert.equal(layoutComment.status(),302);
        const taskData = await (await page.request.get('/api/tasks/'+taskId)).json();
        const originalStatus = taskData.status_id;
        const secondStatus = taskData.status_options.find(status => status.id !== originalStatus).id;
        assert.ok(secondStatus);

        const openTask = async (selector, id) => {
            await Promise.all([
                page.waitForURL(url => url.pathname === '/tasks/' + id),
                page.locator(selector).first().click(),
            ]);
            await page.locator('[data-task-view][data-task-id="'+id+'"]').waitFor();
            assert.equal(await page.locator('.task-view-actions a[href="/tasks/'+id+'/edit"]').count(),1);
        };
        await page.goto('/tasks');
        assert.equal(await page.locator('select[name=project]').inputValue(),'all');
        assert.equal(await page.locator('.task-title[href="/tasks/'+taskId+'"]').count(),1);
        assert.equal(await page.locator('.task-title[href="/tasks/'+looseId+'"]').count(),1);
        assert.equal(await page.locator('.task-title[href="/tasks/'+taskId+'/edit"]').count(),0);
        // A bulk status selection is scoped to the selected tasks, not to all accessible projects.
        const taskCheckbox = id => page.locator('[data-bulk-task][value="'+id+'"]');
        const statusMenu = page.locator('[data-bulk-status]');
        const groupScopes = () => statusMenu.locator('optgroup').evaluateAll(groups => groups.map(group => group.dataset.projectId));
        await taskCheckbox(taskId).check();
        await page.locator('[data-bulk-form] input[value="update_status"]').check();
        assert.deepEqual(await groupScopes(), [projectId]);
        await taskCheckbox(looseId).check();
        assert.deepEqual(new Set(await groupScopes()), new Set([projectId, 'none']));
        await statusMenu.selectOption(String(secondStatus));
        assert.match(await page.locator('[data-bulk-status-count]').textContent(), /1/);
        const looseBefore = (await (await page.request.get('/api/tasks/'+looseId)).json()).status_id;
        await Promise.all([page.waitForURL(/\/tasks\?/), page.locator('[data-bulk-submit]').click()]);
        assert.equal((await (await page.request.get('/api/tasks/'+taskId)).json()).status_id, secondStatus);
        assert.equal((await (await page.request.get('/api/tasks/'+looseId)).json()).status_id, looseBefore);
        assert.equal(await taskCheckbox(looseId).isChecked(), true);
        assert.equal(await taskCheckbox(taskId).isChecked(), false);
        assert.deepEqual(await groupScopes(), ['none']);
        await page.request.post('/tasks/'+taskId+'/status', {form:{_csrf:csrf,status_id:originalStatus}});
        await page.goto('/tasks?project='+projectId);
        await taskCheckbox(taskId).check();
        await page.locator('[data-bulk-form] input[value="update_status"]').check();
        assert.deepEqual(await groupScopes(), [projectId]);
        await page.goto('/tasks');
        await openTask('.task-title[href="/tasks/'+taskId+'"]', taskId);
        assert.equal(await page.locator('.task-view-checklist-row').count(),2);
        assert.equal(await page.locator('.task-view-checklist-row.is-completed').count(),0);
        await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
        await page.locator('[data-copy-task-link]').click();
        await page.locator('[data-copy-task-link-status]').filter({hasText:'Link copied.'}).waitFor();
        assert.equal(await page.evaluate(() => navigator.clipboard.readText()), baseURL + '/tasks/' + taskId);
        await page.locator('.task-view-checklist-row form button').first().click();
        await page.waitForURL(url => url.pathname === '/tasks/' + taskId && url.hash === '#checklist');
        assert.equal(await page.locator('.task-view-checklist-row.is-completed').count(),1);
        await page.locator('#discussion .discussion-surface').click();
        await page.keyboard.type('UIUX card comment');
        await Promise.all([
            page.waitForURL(url => url.pathname === '/tasks/' + taskId && url.hash === '#discussion'),
            page.locator('#discussion .discussion-compose button[type=submit]').click(),
        ]);
        await page.locator('.discussion-comment').filter({hasText:'UIUX card comment'}).waitFor();
        assert.equal(await page.locator('.discussion-comment-meta strong').filter({hasText:username}).count(),1);
        await page.setViewportSize({width:390,height:900});
        assert.ok(await page.locator('.task-view-page').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Task card overflows mobile');
        assert.ok(await page.locator('.task-view-grid').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Task card grid overflows mobile');
        await page.setViewportSize({width:1278,height:900});
        await Promise.all([
            page.waitForURL(url => url.pathname === '/tasks/' + taskId + '/edit'),
            page.locator('.task-view-actions a[href="/tasks/'+taskId+'/edit"]').click(),
        ]);
        await Promise.all([
            page.waitForURL(url => url.pathname === '/tasks/' + taskId),
            page.locator('.task-form .form-actions a[href="/tasks/'+taskId+'"]').click(),
        ]);
        await page.goto('/tasks');
        assert.match(await page.locator('[data-checklist-progress="'+taskId+'"]').textContent(), /☑\s+1\/2/);
        await openTask('.task-title[href="/tasks/'+looseId+'"]', looseId);
        assert.equal(await page.locator('.task-view-checklist-row').count(),0);
        const refreshedTask = await (await page.request.get('/api/tasks/'+taskId)).json();
        assert.equal(refreshedTask.checklist_progress.completed,1);

        // Task card layout: 70/30 columns, independent details height, full-width discussion below,
        // comments before the composer and a single-column mobile order.
        await page.goto('/tasks/'+layoutId);
        await page.locator('[data-task-view][data-task-id="'+layoutId+'"]').waitFor();
        const cardBoxes = () => page.evaluate(() => {
            const box = (selector) => {
                const element = document.querySelector(selector);
                if (!element) return null;
                const rect = element.getBoundingClientRect();
                return {x:rect.x,y:rect.y,width:rect.width,height:rect.height,right:rect.right,bottom:rect.bottom};
            };
            const pageBox = box('.task-view-page');
            return {
                page:pageBox,
                header:box('.task-view-header'),
                grid:box('.task-view-grid'),
                main:box('.task-view-main'),
                side:box('.task-view-side'),
                description:box('.task-view-description'),
                facts:box('.task-view-facts'),
                checklist:box('.task-view-checklist'),
                attachments:box('.task-view-attachments'),
                discussion:box('.task-view-discussion'),
                panel:box('.task-view-discussion > .discussion-panel'),
                thread:box('.task-view-discussion .discussion-thread'),
                compose:box('.task-view-discussion > .discussion-panel > .discussion-compose'),
                footer:box('.task-view-discussion > .discussion-panel > .discussion-compose .discussion-composer-footer'),
                toolbar:box('.task-view-discussion > .discussion-panel > .discussion-compose .discussion-toolbar'),
            };
        });
        const desktop = await cardBoxes();
        assert.ok(desktop.description && desktop.facts && desktop.checklist && desktop.attachments && desktop.discussion);
        assert.ok(Math.abs(desktop.description.y-desktop.facts.y)<2,'Task card description and details must align at the top');
        assert.ok(desktop.description.x < desktop.facts.x && desktop.description.right <= desktop.facts.x,'Task card must have two separate columns');
        const leftRatio = desktop.main.width / desktop.page.width;
        assert.ok(leftRatio>0.65 && leftRatio<0.75,'Task card columns must be roughly 70/30, got '+leftRatio);
        assert.ok(desktop.description.y < desktop.checklist.y && desktop.checklist.y < desktop.attachments.y,'Left task card column order is description, checklist, attachments');
        assert.ok(desktop.facts.height < desktop.grid.height-1,'Task details card must not stretch to the column height');
        assert.ok(desktop.discussion.y >= Math.max(desktop.main.bottom,desktop.side.bottom)-1,'Task discussion must start below both columns');
        assert.ok(Math.abs(desktop.discussion.width-desktop.page.width)<2,'Task discussion must span the card width');
        assert.ok(desktop.thread.y < desktop.compose.y,'Task card comments must precede the comment form');
        assert.ok(desktop.checklist.y-desktop.description.bottom<25,'Checklist must not be pushed down by discussion length');
        assert.ok(desktop.footer.x>=desktop.panel.x && desktop.footer.right<=desktop.panel.right+1,'Composer footer must fit its panel');
        assert.ok(desktop.toolbar.x>=desktop.footer.x && desktop.toolbar.right<=desktop.footer.right+1,'Formatting toolbar must fit the composer width');
        assert.ok(await page.locator('.task-view-discussion > .discussion-panel > .discussion-compose .discussion-composer-footer').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Composer footer overflows desktop');
        assert.ok(await page.locator('.task-view-discussion .discussion-panel').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Task discussion panel overflows desktop');
        await page.setViewportSize({width:390,height:900});
        const mobile = await cardBoxes();
        assert.ok(mobile.description.y < mobile.facts.y && mobile.facts.y < mobile.checklist.y && mobile.checklist.y < mobile.attachments.y && mobile.attachments.y < mobile.discussion.y,'Mobile task card order must be description, details, checklist, attachments, discussion');
        for (const selector of ['.task-view-page','.task-view-description','.task-view-facts','.task-view-checklist','.task-view-attachments','.task-view-discussion','.task-view-discussion > .discussion-panel']) {
            assert.ok(await page.locator(selector).evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Mobile task card overflow in '+selector);
        }
        assert.ok(await page.locator('.task-view-discussion > .discussion-panel > .discussion-compose .discussion-composer-footer').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Mobile composer footer overflows');
        assert.ok(await page.locator('.task-view-discussion > .discussion-panel > .discussion-compose .discussion-toolbar').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Mobile formatting toolbar overflows');
        assert.ok(mobile.toolbar.x>=mobile.footer.x && mobile.toolbar.right<=mobile.footer.right+1,'Mobile formatting toolbar overflows');
        await page.setViewportSize({width:1278,height:900});
        const layoutDelete = await page.request.post('/tasks/'+layoutId+'/delete', {form:{_csrf:csrf}, maxRedirects:0});
        assert.equal(layoutDelete.status(),302);

        await page.goto('/tasks?project=none');
        assert.equal(await page.locator('.task-title[href="/tasks/'+taskId+'"]').count(),0);
        assert.equal(await page.locator('.task-title[href="/tasks/'+looseId+'"]').count(),1);
        await page.goto('/dashboard');
        const overdue = page.locator('.dashboard-overdue-card');
        const next = page.locator('.dashboard-next-card');
        assert.equal(await overdue.locator('a[href="/tasks/'+overdueId+'"]').count(),1);
        assert.equal(await next.locator('a[href="/tasks/'+taskId+'"]').count(),1);
        assert.equal(await next.locator('a[href="/tasks/'+looseId+'"]').count(),0);
        assert.equal(await next.locator('a[href="/tasks/'+overdueId+'"]').count(),0);
        const grouped = page.locator('.status-legend details').first();
        assert.equal(await grouped.locator('summary strong').textContent(),'3');
        await grouped.locator('summary').click();
        assert.equal(await grouped.locator('a').count(),2);
        await openTask('.dashboard-next-card a[href="/tasks/'+taskId+'"]', taskId);
        await page.goto('/board?project=none');
        await page.goto('/board?project=none');
        assert.equal(await page.locator('.task-card[data-task-id="'+taskId+'"]').count(),0);
        assert.equal(await page.locator('.task-card[data-task-id="'+looseId+'"]').count(),1);
        await Promise.all([page.waitForURL(/project=all/),page.locator('select[name=project]').selectOption('all')]);
        assert.equal(await page.locator('select[name=project]').inputValue(),'all');
        const allCard = page.locator('.task-card[data-task-id="'+taskId+'"]');
        const looseCard = page.locator('.task-card[data-task-id="'+looseId+'"]');
        assert.equal(await allCard.count(),1);
        assert.equal(await looseCard.count(),1);
        assert.equal(await allCard.locator('..').getAttribute('data-status-id'),await looseCard.locator('..').getAttribute('data-status-id'));
        const targetColumn = await page.locator('.board-cards').evaluateAll((nodes,{projectId,secondStatus})=>nodes.find(n=>Number(JSON.parse(n.dataset.statusTargets)[projectId])===secondStatus)?.dataset.statusId,{projectId,secondStatus});
        assert.ok(targetColumn);
        await allCard.dragTo(page.locator('.board-cards[data-status-id="'+targetColumn+'"]'));
        await page.waitForFunction(async ({taskId,secondStatus})=>(await (await fetch('/api/tasks/'+taskId)).json()).status_id===secondStatus,{taskId,secondStatus});
        const moved = await (await page.request.get('/api/tasks/'+taskId)).json();
        assert.equal(String(moved.project_id),projectId);
        assert.equal(await allCard.locator('select[name=status_id]').inputValue(),String(secondStatus));
        // The non-JS move form must also preserve the selected board scope.
        const returned = await page.request.post('/tasks/'+taskId+'/status',{form:{_csrf:csrf,status_id:String(originalStatus),board_project:'all'},maxRedirects:0});
        assert.equal(returned.status(),302);
        assert.equal(returned.headers().location,'/board?project=all');
        await page.goto('/board?project='+projectId);
        assert.equal(await page.locator('.task-card-title[href="/tasks/'+taskId+'"]').count(),1);
        for (const width of [1778,1278,768,390]) {
            await page.setViewportSize({width,height:900});
            const bad = await page.locator('.board-cards').evaluateAll(nodes=>nodes.filter(n=>n.scrollWidth>n.clientWidth+1).length);
            assert.equal(bad,0,'Kanban column overflow at '+width);
        }
        await page.setViewportSize({width:1278,height:900});
        await page.goto('/calendar?project='+projectId+'&month=2099-01&mode=all');
        await openTask('.calendar-task[href="/tasks/'+taskId+'"]', taskId);
        await page.goto('/tasks/'+taskId+'/edit');
        for (const width of [1278,390]) {
            await page.setViewportSize({width,height:900});
            const sizes = await page.locator('.form-card').evaluateAll(nodes=>nodes.map(n=>({x:n.getBoundingClientRect().x,w:n.getBoundingClientRect().width})));
            assert.ok(sizes.length>=3);
            assert.ok(sizes.every(n=>Math.abs(n.w-sizes[0].w)<2 && Math.abs(n.x-sizes[0].x)<2),'Form sections not aligned at '+width);
        }
        await page.setViewportSize({width:1278,height:900});
        await page.goto('/projects/'+projectId);
        const statusLink = page.locator('.overview-status-list a[href="/tasks?project='+projectId+'&status_id='+originalStatus+'"]');
        assert.equal(await statusLink.count(),1);
        await statusLink.click();
        await page.waitForURL(/status_id=/);
        assert.equal(await page.locator('select[name=project]').inputValue(),projectId);
        assert.equal(await page.locator('select[data-status-filter-select]').inputValue(),String(originalStatus));
        assert.equal(await page.locator('.task-title[href="/tasks/'+taskId+'"]').count(),1);
        assert.equal(await page.locator('.task-title[href="/tasks/'+looseId+'"]').count(),0);
        await page.goto('/projects/'+projectId);
        const overview = page.locator('.entity-overview-grid .overview-columns');
        assert.equal(await overview.locator('.overview-column').count(),2);
        const fields = await overview.locator('.overview-column').nth(1).locator('.content-card').nth(0).boundingBox();
        const files = await overview.locator('.overview-column').nth(1).locator('.content-card').nth(1).boundingBox();
        assert.ok(files.y-(fields.y+fields.height)<16,'Project overview has a gap');
        await page.setViewportSize({width:390,height:900});
        assert.equal(await page.locator('.overview-column').count(),2);
        // Direct manipulation: independent stacks, overlay tools and row splitting.
        await page.setViewportSize({width:1600,height:1500});
        await page.goto('/dashboard');
        const grid = page.locator('[data-dashboard-layout]');
        const editor = page.locator('[data-dashboard-editor]');
        const form = editor.locator('[data-dashboard-layout-form]');
        const widget = id => grid.locator('[data-widget-id="'+id+'"]');
        const bands = () => grid.locator('[data-widget-row]').evaluateAll(nodes=>nodes.map(row=>[...row.children].map(col=>[...col.children].map(node=>node.dataset.widgetId))));
        const initialBands = await bands();
        assert.deepEqual(initialBands,[[['stats']],[['tip']],[['status','projects','teams'],['overdue','next','stuck']]]);
        const bounds = async id => (await widget(id).locator('[data-dashboard-widget]').boundingBox());
        const normal = await bounds('stats');
        assert.equal(await widget('stats').locator('[data-widget-handle]').isVisible(),false);
        await editor.locator('[data-layout-edit]').click();
        assert.equal(await widget('stats').locator('[data-widget-handle]').isVisible(),true);
        const editing = await bounds('stats');
        assert.equal(normal.width,editing.width);
        assert.equal(normal.height,editing.height);
        assert.equal(await widget('stats').locator('[data-dashboard-widget]').evaluate(node=>getComputedStyle(node).paddingTop),'0px');
        const drag = async (id,target,kind) => {
            const handle=widget(id).locator('[data-widget-handle]');
            await handle.scrollIntoViewIfNeeded();
            const from=await handle.boundingBox();
            const to=await widget(target).boundingBox();
            assert.ok(from && to);
            let x=to.x+to.width/2, y=to.y+to.height-3;
            if(kind==='side'){x=to.x+to.width-8;y=to.y+to.height/2;}
            if(kind==='left'){x=to.x+8;y=to.y+to.height/2;}
            if(kind==='row'){const band=await widget(target).locator('../..').boundingBox();y=band.y-6;}
            await page.mouse.move(from.x+from.width/2,from.y+from.height/2);
            await page.mouse.down();
            await page.mouse.move(x,y,{steps:20});
            const indicator=editor.locator('[data-drop-line]');
            await indicator.waitFor({state:'visible'});
            assert.equal(await indicator.getAttribute('data-drop-kind'),kind==='left'?'side':kind);
            await page.mouse.up();
            assert.equal(await indicator.isVisible(),false);
        };
        // Exact reported bug: counters directly below overdue, not below the left column.
        await drag('stats','overdue','stack');
        assert.deepEqual((await bands())[1],[['status','projects','teams'],['overdue','stats','next','stuck']]);
        const overdueBox=await widget('overdue').boundingBox(), stats=await widget('stats').boundingBox();
        assert.ok(Math.abs(stats.y-overdueBox.y-overdueBox.height-12)<2,'Counters immediately below overdue');
        assert.equal(stats.width,overdueBox.width);
        // Add a third column, then extract a widget into a full-width band.
        await drag('projects','overdue','side');
        assert.deepEqual((await bands())[1],[['status','teams'],['overdue','stats','next','stuck'],['projects']]);
        const widths=await Promise.all(['status','overdue','projects'].map(async id=>(await widget(id).boundingBox()).width));
        assert.ok(Math.max(...widths)-Math.min(...widths)<2);
        await drag('projects','status','row');
        assert.deepEqual((await bands()).slice(1),[[['projects']],[['status','teams'],['overdue','stats','next','stuck']]]);
        assert.ok(Math.abs((await widget('projects').boundingBox()).width-(await grid.boundingBox()).width)<2);
        // Reorder vertically inside a column.
        await drag('next','overdue','stack');
        assert.deepEqual((await bands())[2][1],['overdue','next','stats','stuck']);
        await widget('tip').locator('[data-widget-hide]').click();
        assert.equal(await widget('tip').count(),0);
        await editor.locator('[data-restore-widget=tip]').click();
        assert.deepEqual((await bands()).at(-1),[['tip']]);
        const custom=await bands();
        await Promise.all([page.waitForNavigation(),form.locator('button[value=save]').click()]);
        assert.deepEqual(await bands(),custom);
        assert.equal(await widget('stats').locator('[data-widget-handle]').isVisible(),false);
        await page.reload();
        assert.deepEqual(await bands(),custom);
        await openTask('.dashboard-next-card a[href="/tasks/'+taskId+'"]', taskId);
        await page.goto('/dashboard');
        await editor.locator('[data-layout-edit]').click();
        await widget('stats').locator('[data-widget-hide]').click();
        await editor.locator('[data-layout-cancel]').click();
        assert.deepEqual(await bands(),custom);
        assert.equal(await widget('stats').locator('[data-widget-handle]').isVisible(),false);
        await page.setViewportSize({width:390,height:900});
        assert.ok(await grid.evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Dashboard widgets overflow mobile');
        await editor.locator('[data-layout-edit]').click();
        assert.ok(await editor.evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Editor overflows mobile');
        for(const id of custom.flat(2)) await widget(id).locator('[data-widget-hide]').click();
        assert.deepEqual(await bands(),[]);
        await Promise.all([page.waitForNavigation(),form.locator('button[value=save]').click()]);
        assert.deepEqual(await bands(),[]);
        await editor.locator('[data-layout-edit]').click();
        await Promise.all([page.waitForNavigation(),form.locator('button[value=reset]').click()]);
        assert.deepEqual(await bands(),initialBands);
        assert.deepEqual(errors,[]);
        console.log('UI/UX browser regression passed: dashboard, task filters, task card, comments, kanban, calendar, edit form, project overview.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
