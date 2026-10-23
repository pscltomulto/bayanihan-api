<script setup>
defineProps({ title: { type: String, default: '' } });
</script>

<template>
    <div class="shell">
        <header class="bar">Bayanihan Admin</header>
        <main class="content">
            <h1 v-if="title">{{ title }}</h1>
            <slot />
        </main>
    </div>
</template>

<style>
body {
    margin: 0;
    font-family: system-ui, sans-serif;
    background: #f5f6f8;
    color: #1f2933;
}
.bar {
    padding: 0.9rem 1.5rem;
    background: #14532d;
    color: #fff;
    font-weight: 600;
}
.content {
    max-width: 28rem;
    margin: 2rem auto;
    padding: 1.5rem;
    background: #fff;
    border-radius: 0.5rem;
    box-shadow: 0 1px 3px rgb(0 0 0 / 0.1);
}
.content h1 {
    margin-top: 0;
    font-size: 1.25rem;
}
.field {
    display: block;
    margin-bottom: 1rem;
}
.field input {
    display: block;
    width: 100%;
    box-sizing: border-box;
    margin-top: 0.25rem;
    padding: 0.5rem;
}
.note {
    color: #52606d;
    font-size: 0.875rem;
}
</style>
