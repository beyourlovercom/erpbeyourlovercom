<script setup lang="ts">
import {Head,Link} from '@inertiajs/vue3'
</script>
<template>
<Head title="经销商工作台"/>
<div style="max-width:640px;margin:60px auto;padding:24px">
<h1>经销商工作台</h1>
<p>尚未开通专属业务工作台，或经销商授权已失效。请联系 ERP 管理员配置。</p>
<Link href="/logout" method="post" as="button" class="mvp-button">退出登录</Link>
</div>
</template>
