const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const baseURL = process.env.APP_URL || 'http://127.0.0.1:18080';
const username = process.env.UIUX_TEST_USER || 'uiuxadmin';
const password = process.env.UIUX_TEST_PASSWORD;
assert.ok(password, 'Set UIUX_TEST_PASSWORD for a dedicated test user');

(async () => {
    const browser = await chromium.launch({headless: true});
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
        const taskData = await (await page.request.get('/api/tasks/'+taskId)).json();
        const originalStatus = taskData.status_id;
        const secondStatus = taskData.status_options.find(status => status.id !== originalStatus).id;
        assert.ok(secondStatus);

        const showTask = async selector => {
            await page.locator(selector).first().click();
            const dialog = page.locator('#task-preview-dialog');
            await dialog.waitFor({state:'visible'});
            await dialog.locator('[data-task-preview-title]').filter({hasText:taskTitle}).waitFor();
            assert.ok(await dialog.locator('[data-task-preview-edit]').getAttribute('href'));
            await page.keyboard.press('Escape');
            await dialog.waitFor({state:'hidden'});
        };
        await page.goto('/tasks');
        assert.equal(await page.locator('select[name=project]').inputValue(),'all');
        assert.equal(await page.locator('.task-title[data-task-preview="'+taskId+'"]').count(),1);
        assert.equal(await page.locator('.task-title[data-task-preview="'+looseId+'"]').count(),1);
        await showTask('.task-title[data-task-preview="'+taskId+'"]');
        await page.locator('.task-title[data-task-preview="'+taskId+'"]').click();
        const checklist = page.locator('[data-task-preview-checklist]');
        await checklist.waitFor({state:'visible'});
        assert.equal(await checklist.getAttribute('open'),null);
        assert.equal(await checklist.locator('[data-task-preview-checklist-progress]').textContent(),'0/2');
        await checklist.locator('summary').click();
        const item = checklist.getByRole('checkbox',{name:'UIUX checklist entry'});
        await item.check();
        await checklist.locator('[data-task-preview-checklist-progress]').filter({hasText:'1/2'}).waitFor();
        assert.equal(await page.locator('[data-checklist-progress="'+taskId+'"]').textContent(),'☑ 1/2');
        await page.keyboard.press('Escape');
        await page.locator('.task-title[data-task-preview="'+looseId+'"]').click();
        await page.locator('[data-task-preview-title]').filter({hasText:looseTitle}).waitFor();
        assert.equal(await checklist.isVisible(),false);
        await page.keyboard.press('Escape');
        const refreshedTask = await (await page.request.get('/api/tasks/'+taskId)).json();
        assert.equal(refreshedTask.checklist_progress.completed,1);

        await page.goto('/tasks?project=none');
        assert.equal(await page.locator('.task-title[data-task-preview="'+taskId+'"]').count(),0);
        assert.equal(await page.locator('.task-title[data-task-preview="'+looseId+'"]').count(),1);
        await page.goto('/dashboard');
        const overdue = page.locator('.dashboard-overdue-card');
        const next = page.locator('.dashboard-next-card');
        assert.equal(await overdue.locator('[data-task-preview="'+overdueId+'"]').count(),1);
        assert.equal(await next.locator('[data-task-preview="'+taskId+'"]').count(),1);
        assert.equal(await next.locator('[data-task-preview="'+looseId+'"]').count(),0);
        assert.equal(await next.locator('[data-task-preview="'+overdueId+'"]').count(),0);
        const grouped = page.locator('.status-legend details').first();
        assert.equal(await grouped.locator('summary strong').textContent(),'3');
        await grouped.locator('summary').click();
        assert.equal(await grouped.locator('a').count(),2);
        await showTask('.dashboard-next-card [data-task-preview="'+taskId+'"]');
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
        await showTask('.task-card-title[data-task-preview="'+taskId+'"]');
        for (const width of [1778,1278,768,390]) {
            await page.setViewportSize({width,height:900});
            const bad = await page.locator('.board-cards').evaluateAll(nodes=>nodes.filter(n=>n.scrollWidth>n.clientWidth+1).length);
            assert.equal(bad,0,'Kanban column overflow at '+width);
        }
        await page.setViewportSize({width:1278,height:900});
        await page.goto('/calendar?project='+projectId+'&month=2099-01&mode=all');
        await showTask('[data-task-preview="'+taskId+'"]');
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
        assert.equal(await page.locator('.task-title[data-task-preview="'+taskId+'"]').count(),1);
        assert.equal(await page.locator('.task-title[data-task-preview="'+looseId+'"]').count(),0);
        await page.goto('/projects/'+projectId);
        const overview = page.locator('.entity-overview-grid .overview-columns');
        assert.equal(await overview.locator('.overview-column').count(),2);
        const fields = await overview.locator('.overview-column').nth(1).locator('.content-card').nth(0).boundingBox();
        const files = await overview.locator('.overview-column').nth(1).locator('.content-card').nth(1).boundingBox();
        assert.ok(files.y-(fields.y+fields.height)<16,'Project overview has a gap');
        await page.setViewportSize({width:390,height:900});
        assert.equal(await page.locator('.overview-column').count(),2);
        // Direct manipulation of real widgets, including row splitting and merging.
        await page.setViewportSize({width:1600,height:1500});
        await page.goto('/dashboard');
        const grid = page.locator('[data-dashboard-layout]');
        const editor = page.locator('[data-dashboard-editor]');
        const form = editor.locator('[data-dashboard-layout-form]');
        const widget = id => grid.locator('[data-widget-id="'+id+'"]');
        const rows = () => grid.locator('[data-widget-row]').evaluateAll(nodes=>nodes.map(row=>[...row.children].map(node=>node.dataset.widgetId)));
        const initialRows = await rows();
        assert.deepEqual(initialRows,[['stats'],['tip'],['status','overdue'],['projects','next'],['teams','stuck']]);
        assert.equal(await widget('stats').locator('[data-widget-handle]').count(),1);
        await editor.locator('[data-layout-edit]').click();

        const drag = async (id, target, side) => {
            const handle = widget(id).locator('[data-widget-handle]');
            await handle.scrollIntoViewIfNeeded();
            const from = await handle.boundingBox();
            const to = await widget(target).boundingBox();
            assert.ok(from && to);
            const x = side === 'left' ? to.x + 8 : to.x + to.width - 8;
            const y = side === 'above' ? to.y + 3 : to.y + to.height / 2;
            await page.mouse.move(from.x + from.width/2,from.y + from.height/2);
            await page.mouse.down();
            await page.mouse.move(x,y,{steps:20});
            const indicator = editor.locator('[data-drop-line]');
            await indicator.waitFor({state:'visible'});
            assert.equal(await indicator.getAttribute('data-drop-kind'),side === 'above'?'row':'side');
            await page.mouse.up();
            assert.equal(await indicator.isVisible(),false);
        };
        // One full-width widget becomes a pair, then a three-column row.
        await drag('status','tip','right');
        assert.deepEqual((await rows())[1],['tip','status']);
        await drag('projects','status','right');
        assert.deepEqual((await rows())[1],['tip','status','projects']);
        const widths = await Promise.all(['tip','status','projects'].map(async id=>(await widget(id).boundingBox()).width));
        assert.ok(Math.max(...widths)-Math.min(...widths)<2,'Three equal-width widgets');
        const gridWidth = (await grid.boundingBox()).width;
        assert.ok(Math.abs(widths[0]*3+24-gridWidth)<3,'Three columns fill the row');
        // Inserting above creates a new full-width row and expands the remaining pair.
        await drag('projects','tip','above');
        assert.deepEqual((await rows()).slice(1,3),[['projects'],['tip','status']]);
        assert.ok(Math.abs((await widget('projects').boundingBox()).width-gridWidth)<2);
        assert.ok((await widget('tip').boundingBox()).width>widths[0]);
        // A widget can be reordered within the same row.
        await drag('status','tip','left');
        assert.deepEqual((await rows())[2],['status','tip']);
        await widget('tip').locator('[data-widget-hide]').click();
        assert.equal(await widget('tip').count(),0);
        assert.ok(Math.abs((await widget('status').boundingBox()).width-gridWidth)<2);
        await editor.locator('[data-restore-widget=tip]').click();
        assert.deepEqual((await rows()).at(-1),['tip']);
        const custom = await rows();
        await Promise.all([page.waitForNavigation(),form.locator('button[value=save]').click()]);
        assert.deepEqual(await rows(),custom);
        await page.reload();
        assert.deepEqual(await rows(),custom);
        await showTask('.dashboard-next-card [data-task-preview="'+taskId+'"]');
        // Cancel does not overwrite the saved layout.
        await editor.locator('[data-layout-edit]').click();
        await widget('stats').locator('[data-widget-hide]').click();
        await editor.locator('[data-layout-cancel]').click();
        assert.deepEqual(await rows(),custom);
        // Responsive layout: logical rows stack rather than overflowing.
        await page.setViewportSize({width:390,height:900});
        assert.ok(await grid.evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Dashboard widgets overflow mobile');
        await editor.locator('[data-layout-edit]').click();
        assert.ok(await editor.evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Editor overflows mobile');
        for (const id of custom.flat()) await widget(id).locator('[data-widget-hide]').click();
        assert.deepEqual(await rows(),[]);
        await Promise.all([page.waitForNavigation(),form.locator('button[value=save]').click()]);
        assert.deepEqual(await rows(),[]);
        await editor.locator('[data-layout-edit]').click();
        await Promise.all([page.waitForNavigation(),form.locator('button[value=reset]').click()]);
        assert.deepEqual(await rows(),initialRows);
        assert.deepEqual(errors,[]);
        console.log('UI/UX browser regression passed: dashboard, task filters, previews, kanban, calendar, edit form, project overview.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
