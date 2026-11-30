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
        const overview = page.locator('.entity-overview-grid .overview-columns');
        assert.equal(await overview.locator('.overview-column').count(),2);
        const fields = await overview.locator('.overview-column').nth(1).locator('.content-card').nth(0).boundingBox();
        const files = await overview.locator('.overview-column').nth(1).locator('.content-card').nth(1).boundingBox();
        assert.ok(files.y-(fields.y+fields.height)<16,'Project overview has a gap');
        await page.setViewportSize({width:390,height:900});
        assert.equal(await page.locator('.overview-column').count(),2);
        assert.deepEqual(errors,[]);
        console.log('UI/UX browser regression passed: dashboard, task filters, previews, kanban, calendar, edit form, project overview.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
